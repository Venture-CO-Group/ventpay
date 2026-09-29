<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\Ledger;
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
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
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

        if ($this->alreadyPostedFor($sourceEventId)) {
            return null;
        }

        try {
            return $this->database->connection()->transaction(function () use ($draft, $sourceEventId, $fxRateIds, $fxQuoteDate): PostedEntry {
                [$draft, $bookedLateFrom] = $this->intoAnOpenMonth($draft);

                return $this->write(
                    $draft,
                    createdBy: 'system',
                    approvedBy: null,
                    manual: false,
                    sourceEventId: $sourceEventId,
                    fxRateId: $fxRateIds[0] ?? null,
                    fxQuoteDate: $fxQuoteDate,
                    bookedLateFrom: $bookedLateFrom,
                );
            });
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
            $query->where('currency', $currency);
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
    ): PostedEntry {
        if (! $draft->isBalanced()) {
            throw UnbalancedEntry::between($draft->debitTotal(), $draft->creditTotal());
        }

        $tenantId = $this->tenants->id();
        $entryId = (string) Str::uuid();
        $now = Date::now();

        $sequence = $this->database->connection()->transaction(function () use (
            $draft, $entryId, $tenantId, $createdBy, $approvedBy, $manual, $reverses, $now,
            $sourceEventId, $fxRateId, $fxQuoteDate, $bookedLateFrom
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
}
