<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\FifoConsumption;
use App\Modules\Ledger\Domain\HufNormalisation;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Ledger\Domain\PostedEntry;
use App\Modules\Ledger\Domain\UnbalancedEntry;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Platform\Domain\Money\Allocator;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * The single entry point for writing to the ledger.
 *
 * The database enforces the rules that matter — balance, append-only, one
 * currency per entry, four eyes on a manual entry — and this class refuses the
 * same things earlier so the caller gets a message it can act on. Neither
 * layer is redundant: the checks here are for the developer, the constraints
 * there are for everything that is not this code path.
 */
final class LedgerPoster implements Ledger
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
        private readonly Trace $trace,
        private readonly Currencies $currencies,
        private readonly Tenants $tenantRecords,
    ) {}

    public function post(JournalEntryDraft $draft): PostedEntry
    {
        return $this->database->connection()->transaction(function () use ($draft): PostedEntry {
            // A posting that names its own moment does not get moved: it is
            // refused if that month is final (HUMAN-QUEUE #70).
            $this->refuseAClosedMonth($draft);

            return $this->write($draft, createdBy: 'system', approvedBy: null, manual: false);
        });
    }

    /**
     * Post an entry caused by a domain event, once.
     *
     * Returns null when this event already has an entry. Not an exception,
     * because a redelivery is the normal working of an at-least-once relay —
     * and the alternative, letting the unique violation surface, would make
     * the relay retry an event that is already booked, for ever.
     *
     * @param  list<string>  $fxRateIds
     */
    public function postForEvent(
        JournalEntryDraft $draft,
        string $sourceEventId,
        array $fxRateIds = [],
        ?string $fxQuoteDate = null,
        ?string $billingDocumentId = null,
    ): ?PostedEntry {
        if (count($fxRateIds) > 1) {
            // The book currency is the forint, and every quotation is against
            // it, so one conversion consults one rate. Two means a pivot this
            // schema cannot cite — and citing only the first would look like a
            // complete record of something else.
            throw new RuntimeException(
                'A journal entry cannot cite more than one quotation; this conversion used '
                .count($fxRateIds).'.'
            );
        }

        return $this->once($sourceEventId, function () use ($draft, $sourceEventId, $fxRateIds, $fxQuoteDate, $billingDocumentId): PostedEntry {
            [$draft, $bookedLateFrom] = $this->intoAnOpenMonth($draft);

            $posted = $this->write(
                $draft,
                createdBy: 'system',
                approvedBy: null,
                manual: false,
                sourceEventId: $sourceEventId,
                fxRateId: $fxRateIds[0] ?? null,
                fxQuoteDate: $fxQuoteDate,
                bookedLateFrom: $bookedLateFrom,
                billingDocumentId: $billingDocumentId,
            );

            // In the same transaction: a foreign-currency entry and the
            // difference it realises commit together or not at all.
            if ($billingDocumentId !== null && $draft->currency->code !== $this->defaultCurrency()) {
                $this->realise($draft, $posted, $billingDocumentId, $sourceEventId, $bookedLateFrom);
            }

            return $posted;
        });
    }

    /**
     * A foreign-currency decrease of a liability at the forints it CARRIES,
     * once (M6.14): tokens used or expired.
     *
     * The draft's forint placeholders are replaced by what the document's
     * oldest lots give up, inside the same transaction and under their lock —
     * so the releases of a sale sum to the forints it was booked at, to the
     * unit, and no exchange difference arises. The quotation is the sale's,
     * cited rather than used again.
     *
     * A release larger than what stands is refused: there is no forint value
     * to book the rest at, and inventing one would take the liability below
     * nothing.
     */
    public function postRelease(
        JournalEntryDraft $draft,
        string $sourceEventId,
        string $account,
        string $billingDocumentId,
        ?string $fxRateId,
        ?string $fxQuoteDate,
    ): ?PostedEntry {
        return $this->once($sourceEventId, function () use ($draft, $sourceEventId, $account, $billingDocumentId, $fxRateId, $fxQuoteDate): PostedEntry {
            [$draft, $bookedLateFrom] = $this->intoAnOpenMonth($draft);
            $taken = $this->takeFromLots($billingDocumentId, $account, $draft->currency->code, $draft->debitTotal()->amountMinor);

            if ($taken['unmatched'] !== 0) {
                throw new RuntimeException(sprintf(
                    'Billing document %s has %s less standing on the %s liability than the %s to be released.',
                    $billingDocumentId,
                    Money::of($taken['unmatched'], $draft->currency)->formatted(),
                    $account,
                    $draft->debitTotal()->formatted(),
                ));
            }

            return $this->write(
                HufNormalisation::shared($draft, Money::of($taken['carrying'], new Currency($this->defaultCurrency(), 0))),
                createdBy: 'system',
                approvedBy: null,
                manual: false,
                sourceEventId: $sourceEventId,
                fxRateId: $fxRateId,
                fxQuoteDate: $fxQuoteDate,
                bookedLateFrom: $bookedLateFrom,
                billingDocumentId: $billingDocumentId,
            );
        });
    }

    /**
     * One entry per source event, whoever gets there first.
     *
     * @param  Closure(): PostedEntry  $post
     */
    private function once(string $sourceEventId, Closure $post): ?PostedEntry
    {
        if ($this->alreadyPostedFor($sourceEventId)) {
            return null;
        }

        try {
            return $this->database->connection()->transaction($post);
        } catch (UniqueConstraintViolationException $e) {
            // Two relays reached the same event at once — IF the index that
            // fired was the one on the source event. Any other unique
            // violation swallowed here would leave the relay marking the event
            // published with no entry written: a missing revenue line that
            // nothing ever reports. So the claim is checked rather than
            // assumed.
            if (! $this->alreadyPostedFor($sourceEventId)) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * The entry, moved past the latest standing close if it falls at or before
     * it (HUMAN-QUEUE #70 a).
     *
     * The owner's decision of 2026-09-28: a late event is booked into the
     * first open month and says when it happened (`booked_late_from`); its
     * conversion stays the original moment's, which the caller fixed. "First
     * open" means after the LATEST close, not merely the entry's own month
     * being open: April's close says March was final too, and an entry booked
     * into a never-closed March would move the ground April closed on (the
     * rule `DatabaseReconciliation` holds reopenings to).
     *
     * Under the period lock, shared: a close takes it exclusively, so an entry
     * and a close cannot pass each other — the close waits for the entry, or
     * the entry sees the close.
     *
     * @return array{0: JournalEntryDraft, 1: ?DateTimeImmutable}
     */
    private function intoAnOpenMonth(JournalEntryDraft $draft): array
    {
        $original = $draft->occurredAt ?? Date::now()->toDateTimeImmutable();
        $local = $this->local($original);
        $latest = $this->latestCloseFrom($local);

        if ($latest === null) {
            return [$draft, null];
        }

        $opens = CarbonImmutable::create($latest[0], $latest[1], 1, 0, 0, 0, $local->getTimezone())
            ->addMonthNoOverflow()
            ->startOfMonth();

        return [
            new JournalEntryDraft($draft->description, $draft->currency, $draft->lines, $opens->utc()->toDateTimeImmutable()),
            $original,
        ];
    }

    /**
     * For an entry whose date a person or a caller chose: refused, not moved.
     */
    private function refuseAClosedMonth(JournalEntryDraft $draft): void
    {
        $local = $this->local($draft->occurredAt ?? Date::now()->toDateTimeImmutable());
        $latest = $this->latestCloseFrom($local);

        if ($latest !== null) {
            throw new RuntimeException(sprintf(
                'The books are closed through %04d-%02d; an entry dated %s cannot be written there. Reopen the month (ventpay:reopen-period) or date it later.',
                $latest[0],
                $latest[1],
                $local->format('Y-m-d'),
            ));
        }
    }

    /**
     * The moment in the tenant's calendar, with the period lock taken.
     */
    private function local(DateTimeImmutable $moment): CarbonImmutable
    {
        $this->database->connection()->statement(
            'select pg_advisory_xact_lock_shared(hashtext(?), hashtext(?))',
            [DatabaseReconciliation::PERIOD_LOCK_NAMESPACE, $this->tenants->id()],
        );

        return CarbonImmutable::instance($moment)->setTimezone($this->tenantRecords->timezone());
    }

    /**
     * The latest standing close at or after this month, as [year, month].
     *
     * @return array{0: int, 1: int}|null
     */
    private function latestCloseFrom(CarbonImmutable $local): ?array
    {
        $index = (int) $local->format('Y') * 12 + (int) $local->format('n');

        $row = $this->database->connection()->table('accounting_periods')
            ->whereNull('reopened_at')
            ->whereRaw('year * 12 + month >= ?', [$index])
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first(['year', 'month']);

        return $row === null ? null : [(int) $row->year, (int) $row->month];
    }

    /**
     * The quotation the first of these events' entries cited, if one was
     * booked (HUMAN-QUEUE #70): a correction books only against a booked
     * document, and converts at that entry's quote.
     *
     * @param  list<string>  $sourceEventIds
     * @return array{fx_quote_date: ?string, fx_rate_id: ?string}|null
     */
    public function bookedEntryFor(array $sourceEventIds): ?array
    {
        $entry = $this->entries()->whereIn('source_event_id', $sourceEventIds)->first(['fx_quote_date', 'fx_rate_id']);

        return $entry === null ? null : [
            'fx_quote_date' => $entry->fx_quote_date === null ? null : (string) $entry->fx_quote_date,
            'fx_rate_id' => $entry->fx_rate_id === null ? null : (string) $entry->fx_rate_id,
        ];
    }

    /**
     * Whether this event already has an entry.
     *
     * Impure by declaration, and the declaration matters: the answer changes
     * between the check before the write and the check after a unique
     * violation — that is the whole point of asking twice. Without the tag the
     * analyser remembers the first answer and reads the second check as dead
     * code, which is exactly backwards.
     *
     * @phpstan-impure
     */
    private function alreadyPostedFor(string $sourceEventId): bool
    {
        return $this->entries()->where('source_event_id', $sourceEventId)->exists();
    }

    public function postManual(JournalEntryDraft $draft, string $createdBy, string $approvedBy): PostedEntry
    {
        if ($createdBy === $approvedBy) {
            // Specifikáció 14.4: a manual entry needs two people. One person
            // approving their own correction is the whole failure mode.
            throw new InvalidArgumentException(
                'A manual journal entry must be approved by someone other than its author.'
            );
        }

        if ($createdBy === '' || $approvedBy === '') {
            throw new InvalidArgumentException('A manual journal entry needs both an author and an approver.');
        }

        return $this->database->connection()->transaction(function () use ($draft, $createdBy, $approvedBy): PostedEntry {
            // A person's correction is refused in a closed month, never moved:
            // they chose the date, and a close says that month is final.
            $this->refuseAClosedMonth($draft);

            return $this->write($draft, $createdBy, $approvedBy, manual: true);
        });
    }

    public function reverse(string $entryId, string $description): PostedEntry
    {
        $entry = $this->entries()->where('id', $entryId)->first();

        if ($entry === null) {
            throw new InvalidArgumentException("No journal entry {$entryId} in this tenant.");
        }

        if ($this->entries()->where('reverses_entry_id', $entryId)->exists()) {
            // Reversing twice would leave the accounts balanced and the
            // history unreadable.
            throw new RuntimeException("Journal entry {$entryId} has already been reversed.");
        }

        if (($entry->billing_document_id !== null && (string) $entry->currency !== $this->defaultCurrency())
            || $this->entries()->where('realises_entry_id', $entryId)->exists()
            || $entry->realises_currency !== null) {
            // An exchange position moved with it (ADR 0011): any foreign entry
            // on a document opens or consumes lots — even one consuming at no
            // difference (A15 re-review) —, or it realised one, or IS one. A mirror entry
            // would leave the lots and the other half standing — refused, for a
            // person to undo the whole move (A15 reviews).
            throw new RuntimeException("Journal entry {$entryId} moved an exchange position; it cannot be reversed on its own.");
        }

        $currency = $this->currencies->get((string) $entry->currency);

        $lines = $this->lines()
            ->where('journal_entry_id', $entryId)
            ->orderBy('line_number')
            ->get()
            ->map(fn (object $line): JournalLineDraft => $this->draftFrom($line, $currency)->mirrored())
            ->all();

        $draft = new JournalEntryDraft(
            description: $description,
            currency: $currency,
            lines: $lines,
        );

        return $this->database->connection()->transaction(function () use ($draft, $entryId, $entry): PostedEntry {
            // Dated now — which, at a month end, can be a month being closed.
            [$draft, $bookedLateFrom] = $this->intoAnOpenMonth($draft);

            return $this->reversal($draft, $entryId, $entry, $bookedLateFrom);
        });
    }

    private function reversal(JournalEntryDraft $draft, string $entryId, object $entry, ?DateTimeImmutable $bookedLateFrom): PostedEntry
    {
        return $this->write(
            $draft,
            createdBy: 'system',
            approvedBy: null,
            manual: false,
            reverses: $entryId,
            // The original's citation, carried over. A counter-entry converts
            // nothing — it mirrors amounts that were already converted — and a
            // reversal that cited a different day's quotation would not cancel
            // the forint figures it is undoing.
            fxRateId: $entry->fx_rate_id === null ? null : (string) $entry->fx_rate_id,
            fxQuoteDate: $entry->fx_quote_date === null ? null : (string) $entry->fx_quote_date,
            bookedLateFrom: $bookedLateFrom,
        );
    }

    public function balance(string $accountCode, ?string $currency = null): Money
    {
        $this->assertAccountExists($accountCode);

        $query = $this->lines()->where('account_code', $accountCode);

        if ($currency !== null) {
            $query->where('currency', $currency)
                // Not the forint adjustments that realise or revalue a FOREIGN
                // position (ADR 0011): they are forints only in the book
                // column; in a per-currency balance — a reconciliation against
                // the provider's forint balance — they are not forints anyone
                // holds.
                ->whereNotExists(fn (Builder $entries) => $entries->from('journal_entries')
                    ->whereColumn('journal_entries.id', 'journal_lines.journal_entry_id')
                    ->whereNotNull('journal_entries.realises_currency'));
        }

        /** @var object{debits: int|string, credits: int|string}|null $totals */
        $totals = $query->selectRaw(
            'coalesce(sum(debit_minor), 0) as debits, coalesce(sum(credit_minor), 0) as credits'
        )->first();

        // A debit balance is positive and a credit balance negative, so a
        // revenue account reads as a credit and an asset as a debit — the
        // reporting layer decides how to present that.
        $net = (int) ($totals->debits ?? 0) - (int) ($totals->credits ?? 0);

        return Money::of($net, $this->currencies->get($currency ?? $this->defaultCurrency()));
    }

    public function balanceInHuf(string $accountCode): Money
    {
        $this->assertAccountExists($accountCode);

        /** @var object{debits: int|string, credits: int|string}|null $totals */
        $totals = $this->lines()
            ->where('account_code', $accountCode)
            ->selectRaw(
                'coalesce(sum(case when debit_minor > 0 then huf_amount_minor else 0 end), 0) as debits,
                 coalesce(sum(case when credit_minor > 0 then huf_amount_minor else 0 end), 0) as credits'
            )
            ->first();

        $net = (int) ($totals->debits ?? 0) - (int) ($totals->credits ?? 0);

        return Money::of($net, $this->currencies->get('HUF'));
    }

    public function isAuthoritative(): bool
    {
        // HUMAN-QUEUE #1: an accountant reviews the chart of accounts and the
        // mappings before this can be true. Until then the ledger writes, and
        // every report marks its numbers provisional.
        return (bool) Config::get('ventpay.live.ledger_authoritative');
    }

    private function write(
        JournalEntryDraft $draft,
        string $createdBy,
        ?string $approvedBy,
        bool $manual,
        ?string $reverses = null,
        ?string $sourceEventId = null,
        ?string $fxRateId = null,
        ?string $fxQuoteDate = null,
        ?DateTimeImmutable $bookedLateFrom = null,
        ?string $billingDocumentId = null,
        ?string $realisesEntryId = null,
        ?string $realisesCurrency = null,
    ): PostedEntry {
        if (! $draft->isBalanced()) {
            throw UnbalancedEntry::between($draft->debitTotal(), $draft->creditTotal());
        }

        $tenantId = $this->tenants->id();
        $entryId = (string) Str::uuid();
        $now = Date::now();

        $sequence = $this->database->connection()->transaction(function () use (
            $draft, $entryId, $tenantId, $createdBy, $approvedBy, $manual, $reverses, $now,
            $sourceEventId, $fxRateId, $fxQuoteDate, $bookedLateFrom, $billingDocumentId, $realisesEntryId, $realisesCurrency
        ): int {
            $this->entries()->insert([
                'id' => $entryId,
                'tenant_id' => $tenantId,
                'occurred_at' => $draft->occurredAt ?? $now,
                'description' => $draft->description,
                'currency' => $draft->currency->code,
                // What the entry claims to contain; the deferred check holds
                // the lines to it, in this transaction and in every later one.
                'line_count' => count($draft->lines),
                'total_minor' => $draft->debitTotal()->amountMinor,
                'reverses_entry_id' => $reverses,
                'source_event_id' => $sourceEventId,
                'fx_rate_id' => $fxRateId,
                'fx_quote_date' => $fxQuoteDate,
                'booked_late_from' => $bookedLateFrom,
                'billing_document_id' => $billingDocumentId,
                'realises_entry_id' => $realisesEntryId,
                'realises_currency' => $realisesCurrency,
                'manual' => $manual,
                'created_by' => $createdBy,
                'approved_by' => $approvedBy,
                'trace_id' => $this->trace->id(),
                // The writing transaction, so a paged export can tell a row
                // that is settled from one whose transaction may still be in
                // flight. `sequence` is taken at INSERT and visibility follows
                // COMMIT; those orders differ, and a reader paging by sequence
                // alone can step past an entry that has not appeared yet and
                // never come back for it.
                'xact_id' => $this->database->connection()->raw('pg_current_xact_id()::text::bigint'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($draft->lines as $index => $line) {
                $this->lines()->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'journal_entry_id' => $entryId,
                    'line_number' => $index + 1,
                    'account_code' => $line->accountCode,
                    'debit_minor' => $line->debitMinor(),
                    'credit_minor' => $line->creditMinor(),
                    'currency' => $line->amount->currency->code,
                    'huf_amount_minor' => $line->hufAmount->amountMinor,
                    'created_at' => $now,
                ]);
            }

            // The balance trigger is deferred, so it fires at commit — which
            // may be far from here if the caller wraps this in a larger
            // transaction. Forcing it now means an unbalanced entry raises at
            // the write site, where the stack trace is still useful, while the
            // deferred check remains the backstop for anything that bypasses
            // this class.
            $connection = $this->database->connection();
            // By name, not `all`: an outer transaction may have set some other
            // constraint immediate on purpose, and `all` would silently take
            // that back for the rest of it.
            $constraints = 'journal_entries_balanced, journal_lines_balanced';
            $connection->statement("set constraints {$constraints} immediate");
            // And back to deferred: IMMEDIATE stays in force for the rest of
            // the transaction, so leaving it on would make the *next* entry's
            // header row fail its balance check before its lines exist.
            $connection->statement("set constraints {$constraints} deferred");

            // Inside the transaction: a committed journal entry with no audit
            // row is exactly the state that cannot be reconstructed later, and
            // there is no reason for the two to be able to disagree — same
            // database, same connection.
            $this->audit->record(
                action: $reverses === null ? 'journal_entry.posted' : 'journal_entry.reversed',
                resourceType: 'journal_entry',
                resourceId: $entryId,
                actor: $manual ? AuditActor::member($createdBy) : AuditActor::system(),
                changes: [
                    'description' => $draft->description,
                    'currency' => $draft->currency->code,
                    'debit_total_minor' => $draft->debitTotal()->amountMinor,
                    'reverses_entry_id' => $reverses,
                    'approved_by' => $approvedBy,
                ],
            );

            return (int) $this->entries()->where('id', $entryId)->value('sequence');
        });

        return new PostedEntry($entryId, $sequence, $reverses);
    }

    /**
     * A forint adjustment that is not a domain event's entry — a period-end
     * revaluation (ADR 0011). Idempotent on its source id, under the period
     * lock like every posting, in forints, naming the currency it adjusts.
     */
    public function postAdjustment(JournalEntryDraft $draft, string $sourceEventId, ?string $billingDocumentId, string $realisesCurrency, ?string $fxRateId = null, ?string $fxQuoteDate = null): ?PostedEntry
    {
        if ($this->alreadyPostedFor($sourceEventId)) {
            return null;
        }

        return $this->database->connection()->transaction(function () use ($draft, $sourceEventId, $billingDocumentId, $realisesCurrency, $fxRateId, $fxQuoteDate): PostedEntry {
            [$draft, $bookedLateFrom] = $this->intoAnOpenMonth($draft);

            return $this->write(
                $draft,
                createdBy: 'system',
                approvedBy: null,
                manual: false,
                sourceEventId: $sourceEventId,
                // The quotation the revaluation used, cited as every conversion
                // is (money.md).
                fxRateId: $fxRateId,
                fxQuoteDate: $fxQuoteDate,
                bookedLateFrom: $bookedLateFrom,
                billingDocumentId: $billingDocumentId,
                realisesCurrency: $realisesCurrency,
            );
        });
    }

    /**
     * The realised exchange difference of a foreign-currency entry on a
     * document (ADR 0011, owner decisions 2026-10-15).
     *
     * The receivable (1200), the token liability (2300) and the refund
     * liability (2400) are positions per document and currency. An increase opens a lot with its own forints; a
     * decrease takes the oldest lots (FIFO) and their forints. Where the
     * forints the decrease is booked at differ from what the lots carried, the
     * difference is booked in forints, on its own entry, against 4800
     * Árfolyamnyereség or 5400 Árfolyamveszteség — the one-currency rule of
     * an entry stays whole. Other accounts carry no position: VAT is fixed by
     * the documents' own rates (#70 b), revenue is what it was.
     */
    private function realise(JournalEntryDraft $draft, PostedEntry $entry, string $documentId, string $sourceEventId, ?DateTimeImmutable $bookedLateFrom): void
    {
        $currency = $draft->currency->code;

        foreach ($draft->lines as $index => $line) {
            if (! in_array($line->accountCode, ['1200', '2300', '2400'], true)) {
                continue;
            }

            $increases = ($line->accountCode === '1200') === $line->isDebit;
            $amount = $line->amount->amountMinor;
            $huf = $line->hufAmount->amountMinor;

            if ($increases) {
                $this->lots()->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenants->id(),
                    'billing_document_id' => $documentId,
                    'account_code' => $line->accountCode,
                    'currency' => $currency,
                    'journal_entry_id' => $entry->id,
                    'amount_remaining_minor' => $amount,
                    'huf_remaining_minor' => $huf,
                    'created_at' => Date::now(),
                    'updated_at' => Date::now(),
                ]);

                continue;
            }

            $result = $this->takeFromLots($documentId, $line->accountCode, $currency, $amount);

            // Only the part the lots covered realises anything; a part with no
            // lot (a position from before lots were kept) is booked at its
            // own forints, as before.
            $matchedHuf = $result['unmatched'] === 0
                ? $huf
                : Allocator::largestRemainder($huf, [$amount - $result['unmatched'], $result['unmatched']])[0];
            $difference = $matchedHuf - $result['carrying'];

            if ($difference !== 0) {
                $this->writeDifference($line->accountCode, $difference, $draft, $entry, $documentId, $currency, $sourceEventId, $index, $bookedLateFrom);
            }
        }
    }

    /**
     * Takes an amount off a document's oldest lots on one account (FIFO), and
     * says what forints went with it and how much no lot covered.
     *
     * @return array{carrying: int, unmatched: int}
     */
    private function takeFromLots(string $documentId, string $account, string $currency, int $amount): array
    {
        $lots = $this->lots()
            ->where('billing_document_id', $documentId)
            ->where('account_code', $account)
            ->where('currency', $currency)
            ->where('amount_remaining_minor', '>', 0)
            ->orderBy('seq')
            ->lockForUpdate()
            ->get(['id', 'amount_remaining_minor', 'huf_remaining_minor']);

        $result = FifoConsumption::consume($lots->map(fn (object $lot): array => [
            'id' => (string) $lot->id,
            'amount' => (int) $lot->amount_remaining_minor,
            'huf' => (int) $lot->huf_remaining_minor,
        ])->all(), $amount);

        foreach ($result['takes'] as $take) {
            $this->lots()->where('id', $take['id'])->update([
                'amount_remaining_minor' => $this->database->connection()->raw('amount_remaining_minor - '.(int) $take['amount']),
                'huf_remaining_minor' => $this->database->connection()->raw('huf_remaining_minor - '.(int) $take['huf']),
                'updated_at' => Date::now(),
            ]);
        }

        return ['carrying' => $result['carrying'], 'unmatched' => $result['unmatched']];
    }

    /**
     * The difference as its own forint entry. Booked more forints off the
     * receivable than it carried: it gained; fewer: it lost. Took more
     * forints off a liability (2300, 2400) than it carried: we lost; fewer: we
     * gained.
     */
    private function writeDifference(string $account, int $difference, JournalEntryDraft $draft, PostedEntry $entry, string $documentId, string $currency, string $sourceEventId, int $index, ?DateTimeImmutable $bookedLateFrom): void
    {
        $huf = new Currency($this->defaultCurrency(), 0);
        $money = Money::of(abs($difference), $huf);
        $gain = ($account === '1200') === ($difference > 0);

        $lines = match (true) {
            $account === '1200' && $gain => [JournalLineDraft::debit('1200', $money, $money), JournalLineDraft::credit('4800', $money, $money)],
            $account === '1200' => [JournalLineDraft::debit('5400', $money, $money), JournalLineDraft::credit('1200', $money, $money)],
            $gain => [JournalLineDraft::debit($account, $money, $money), JournalLineDraft::credit('4800', $money, $money)],
            default => [JournalLineDraft::debit('5400', $money, $money), JournalLineDraft::credit($account, $money, $money)],
        };

        $this->write(
            new JournalEntryDraft($gain ? 'Realised exchange gain' : 'Realised exchange loss', $huf, $lines, $draft->occurredAt),
            createdBy: 'system',
            approvedBy: null,
            manual: false,
            // Deterministic per line of the entry it realises.
            sourceEventId: Uuid::uuid5('11a7e0b6-8f3d-4c52-a8e1-3b9d6f0c2e47', $sourceEventId.':'.$index)->toString(),
            bookedLateFrom: $bookedLateFrom,
            billingDocumentId: $documentId,
            realisesEntryId: $entry->id,
            realisesCurrency: $currency,
        );
    }

    private function draftFrom(object $line, Currency $currency): JournalLineDraft
    {
        $amount = Money::of(
            (int) $line->debit_minor + (int) $line->credit_minor,
            $currency
        );

        $huf = Money::of((int) $line->huf_amount_minor, $this->currencies->get('HUF'));

        return (int) $line->debit_minor > 0
            ? JournalLineDraft::debit((string) $line->account_code, $amount, $huf)
            : JournalLineDraft::credit((string) $line->account_code, $amount, $huf);
    }

    private function assertAccountExists(string $accountCode): void
    {
        $exists = $this->database->connection()
            ->table('ledger_accounts')
            ->where('code', $accountCode)
            ->exists();

        if (! $exists) {
            // Not zero: a balance query against an account that does not exist
            // is a typo in a report, and a silent zero would be believed.
            throw new InvalidArgumentException("No ledger account {$accountCode} exists.");
        }
    }

    private function defaultCurrency(): string
    {
        return (string) Config::get('ventpay.money.ledger_currency');
    }

    private function entries(): Builder
    {
        return $this->database->connection()->table('journal_entries');
    }

    private function lines(): Builder
    {
        return $this->database->connection()->table('journal_lines');
    }

    private function lots(): Builder
    {
        return $this->database->connection()->table('fx_lots');
    }
}
