<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingCycleDocuments;
use App\Modules\Billing\Domain\Documents\DocumentSource;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\OpenDocumentWindow;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use RuntimeException;

final readonly class DatabaseBillingCycleDocuments implements BillingCycleDocuments
{
    public function __construct(
        private DatabaseManager $database,
        private Currencies $currencies,
        private DocumentTax $tax,
        private TaxDeterminations $determinations,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    /**
     * Parked drafts — and run-raised drafts with neither a reason nor a
     * determination: those were raised before #73 wired the tax in, carry a
     * hardcoded zero, and `finalize()` refuses them. Left out, they failed
     * every hour for ever; here they get the tax asked for like any other.
     */
    public function awaitingTaxReview(): array
    {
        // A token package's parked draft too (M6.4b): the tax rate table is
        // empty until #45 is loaded, so every sale parks, and nothing else
        // asks again. Finalising one stays the order's business — see
        // `readyToFinalize()`, which does not list them.
        $parked = $this->ids($this->anyDraft()->whereNotNull('tax_review_reason'));

        $undetermined = array_values(array_filter(
            $this->ids($this->anyDraft()->whereNull('tax_review_reason')),
            fn (string $id): bool => $this->determinations->forDocument($id) === null,
        ));

        return array_values(array_unique([...$parked, ...$undetermined]));
    }

    public function reassessTax(string $documentId): bool
    {
        // Assessed BEFORE the lock. The engine may call VIES for a
        // cross-border business customer, and a slow VIES must not hold the
        // draft's row — a finalise or an operator waiting on it would wait for
        // the network. Under the lock only the re-check and the write happen,
        // and an assessment of a draft that moved meanwhile is thrown away.
        $row = $this->table('billing_documents')->where('id', $documentId)->first();

        if ($row === null || ! $this->needsTax($row, $documentId)) {
            return false;
        }

        $currency = $this->currencies->get((string) $row->currency);
        $lines = $this->linesOf($documentId);

        $assessed = $this->tax->assess(
            (string) $row->customer_id,
            Money::of((int) $row->subtotal_minor, $currency),
            $lines->map(fn (object $line): array => [
                // A gross line's amount is its LISTED GROSS, read from the column
                // that holds it — and an undecided gross line carries the gross in
                // `amount_minor` too; if they differ the tax was already taken out
                // once, and extracting it again would be a second rounding.
                'amount' => Money::of($this->listedAmount($line), $currency),
                'tax_point_at' => Carbon::parse((string) $line->tax_point_at),
                // A gross-priced line (M7.4) waits here as its gross, with no tax
                // on it yet; the tax is extracted from it now.
                'inclusive' => $line->gross_amount_minor !== null,
            ])->all(),
            Carbon::parse((string) $row->period_end),
            $row->created_at === null
                ? throw new InvalidArgumentException("Billing document {$documentId} does not say when it was raised.")
                : Carbon::parse((string) $row->created_at),
            // What the document was raised to ask for: `standard` for a
            // subscription's, the package's kind for a token sale.
            (string) $row->tax_rate_kind,
        );

        return (bool) $this->database->connection()->transaction(function () use ($documentId, $row, $lines, $assessed, $currency): bool {
            // Held, and re-checked: two cycles reassessing the same draft
            // would otherwise both record a determination, and the second
            // would hit the one-per-document index mid-transaction.
            $locked = $this->table('billing_documents')->where('id', $documentId)->lockForUpdate()->first();

            if ($locked === null
                || ! $this->needsTax($locked, $documentId)
                || (int) $locked->subtotal_minor !== (int) $row->subtotal_minor
                || $this->fingerprint($this->linesOf($documentId)) !== $this->fingerprint($lines)) {
                return false;
            }

            $now = Date::now();

            if ($assessed->decision === null) {
                if ($assessed->reviewReason !== $locked->tax_review_reason) {
                    // Still undecidable, for a different reason now — the one
                    // a person reads should be the current one. A domain write,
                    // so it goes into the audit like every other.
                    $this->table('billing_documents')->where('id', $documentId)->update([
                        'tax_review_reason' => $assessed->reviewReason,
                        'updated_at' => $now,
                    ]);

                    $this->audit->record(
                        action: 'billing_document.tax_review_changed',
                        resourceType: 'billing_document',
                        resourceId: $documentId,
                        actor: $this->actors->actor(),
                        changes: [
                            'previous_review_reason' => $locked->tax_review_reason === null ? null : (string) $locked->tax_review_reason,
                            'review_reason' => (string) $assessed->reviewReason,
                        ],
                    );
                }

                return false;
            }

            foreach ($lines as $index => $line) {
                $net = $assessed->lineNet($index, Money::of($this->listedAmount($line), $currency));

                $this->table('billing_document_lines')->where('id', $line->id)->update([
                    'tax_rate_id' => $assessed->decision->taxRateId,
                    // A gross-priced line becomes its net (one unit at the net,
                    // as the run states it) and its tax in the same write: the
                    // table holds `amount + tax = gross` and `amount = unit x
                    // quantity` at every moment.
                    ...($line->gross_amount_minor === null ? [] : [
                        'quantity' => 1,
                        'unit_amount_minor' => $net->amountMinor,
                        'amount_minor' => $net->amountMinor,
                    ]),
                    'tax_amount_minor' => $assessed->lineTax($index),
                    'updated_at' => $now,
                ]);
            }

            // The net of a document with gross lines is not the subtotal it was
            // parked with; the tax base is the net the lines now state.
            $subtotal = $assessed->subtotal(Money::of((int) $locked->subtotal_minor, $currency))->amountMinor;

            // The tax base is the subtotal — the run writes no header discount
            // (`discount_minor` is always 0 today). The day one is written, the
            // base has to become subtotal + discount, or the discount is taxed.
            $total = $subtotal + (int) $locked->discount_minor + $assessed->tax->amountMinor;

            $this->table('billing_documents')->where('id', $documentId)->update([
                'subtotal_minor' => $subtotal,
                'tax_minor' => $assessed->tax->amountMinor,
                'total_minor' => $total,
                'tax_review_reason' => null,
                'updated_at' => $now,
            ]);

            $this->determinations->record($documentId, $assessed->decision);

            // The amount on this draft changed after it was raised; the audit
            // has to say from what and why, or "where did this total come
            // from" has no answer a year later.
            $this->audit->record(
                action: 'billing_document.tax_decided',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: [
                    'previous_review_reason' => $locked->tax_review_reason === null ? null : (string) $locked->tax_review_reason,
                    'previous_subtotal_minor' => (int) $locked->subtotal_minor,
                    'previous_tax_minor' => (int) $locked->tax_minor,
                    'previous_total_minor' => (int) $locked->total_minor,
                    'subtotal_minor' => $subtotal,
                    'tax_minor' => $assessed->tax->amountMinor,
                    'total_minor' => $total,
                    'currency' => $currency->code,
                ],
            );

            return true;
        });
    }

    // "Run-raised" is read from the subscription, not from `billing_run_id`:
    // the run's log is prunable and the reference is nulled with it, and a
    // draft must not fall out of the cycle because its log was tidied away.
    public function readyToFinalize(): array
    {
        return array_values(array_filter(
            $this->ids($this->drafts()->whereNull('tax_review_reason')),
            fn (string $id): bool => $this->determinations->forDocument($id) !== null,
        ));
    }

    public function tokenDraftsReady(Carbon $at): array
    {
        return array_values(array_filter(
            $this->ids($this->tokenDrafts()->whereNull('tax_review_reason')->where('period_end', '>', $at)),
            fn (string $id): bool => $this->determinations->forDocument($id) !== null,
        ));
    }

    public function tokenDraftsExpired(Carbon $at): array
    {
        return $this->ids($this->tokenDrafts()->where('period_end', '<=', $at));
    }

    public function tokenDocumentsUncharged(Carbon $since): array
    {
        // The payments are Payments' table; which of these saw one is asked
        // through its contract by the caller.
        return $this->ids($this->openTokenDocuments()->where('finalized_at', '>=', $since));
    }

    public function tokenDocumentsOpenBefore(Carbon $since): array
    {
        return $this->ids($this->openTokenDocuments()->where('finalized_at', '<', $since));
    }

    public function tokenDocumentsPaidSince(Carbon $since): array
    {
        return $this->ids($this->table('billing_documents')
            ->where('status', DocumentStatus::Paid->value)
            ->where('source', DocumentSource::TokenPackage->value)
            // From the payment, not from the last change (#88); a row paid
            // before `paid_at` existed reads as it did.
            ->whereRaw('coalesce(paid_at, updated_at) >= ?', [$since]));
    }

    public function tokenDocumentsPaidBetween(Carbon $from, Carbon $until): array
    {
        return $this->ids($this->table('billing_documents')
            ->where('status', DocumentStatus::Paid->value)
            ->where('source', DocumentSource::TokenPackage->value)
            ->whereRaw('coalesce(paid_at, updated_at) >= ?', [$from])
            ->whereRaw('coalesce(paid_at, updated_at) < ?', [$until]));
    }

    public function paidAt(string $documentId): ?Carbon
    {
        $row = $this->table('billing_documents')->where('id', $documentId)->first(['paid_at', 'updated_at', 'status']);

        if ($row === null || (string) $row->status !== DocumentStatus::Paid->value) {
            return null;
        }

        return Carbon::parse((string) ($row->paid_at ?? $row->updated_at));
    }

    private function openTokenDocuments(): Builder
    {
        return $this->table('billing_documents')
            ->where('status', DocumentStatus::Open->value)
            ->where('source', DocumentSource::TokenPackage->value);
    }

    // NO cutoff (PR #101 review, round 2 NIT): the two clocks that decide
    // whether one is chargeable — `finalized_at` AND `period_end`, both
    // extended by that document's OWN stop overlap — are the caller's own
    // question now, not SQL's. A `$since` here used to look like a
    // prefilter; it was not one, because the caller already asked every row
    // it returned the same per-document question, with a bound wide enough
    // to never actually exclude a row the caller would go on to re-ask
    // about — so it filtered nothing, cost a second query, and a reader
    // could mistake it for doing work it did not do.
    public function openSubscriptionDocuments(): array
    {
        return $this->windowRows($this->table('billing_documents')
            ->where('status', DocumentStatus::Open->value)
            ->whereNotNull('subscription_id'));
    }

    /**
     * A draft that still needs its tax: parked with a reason, or carrying no
     * determination at all.
     */
    private function needsTax(object $row, string $documentId): bool
    {
        if ($row->status !== DocumentStatus::Draft->value) {
            return false;
        }

        return $row->tax_review_reason !== null || $this->determinations->forDocument($documentId) === null;
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function linesOf(string $documentId): Collection
    {
        return $this->table('billing_document_lines')
            ->where('billing_document_id', $documentId)
            ->orderBy('line_number')
            ->get(['id', 'amount_minor', 'gross_amount_minor', 'tax_point_at'])
            ->values();
    }

    /**
     * @throws \LogicException on an undecided gross line whose amount is not its gross
     */
    private function listedAmount(object $line): int
    {
        if ($line->gross_amount_minor === null) {
            return (int) $line->amount_minor;
        }

        if ((int) $line->amount_minor !== (int) $line->gross_amount_minor) {
            throw new \LogicException("Line {$line->id} is a gross line whose amount is not its gross: the tax was already extracted.");
        }

        return (int) $line->gross_amount_minor;
    }

    /**
     * The lines as the assessment saw them: which rows, what amount, which
     * day. A draft rebuilt with the same amounts but different rows would
     * otherwise pass, and the tax would be written to rows that are gone.
     *
     * @param  Collection<int, \stdClass>  $lines
     * @return list<string>
     */
    private function fingerprint(Collection $lines): array
    {
        return $lines->map(fn (object $line): string => $line->id.'|'.$line->amount_minor.'|'.$line->tax_point_at)->values()->all();
    }

    private function tokenDrafts(): Builder
    {
        return $this->anyDraft()->where('source', DocumentSource::TokenPackage->value);
    }

    private function anyDraft(): Builder
    {
        return $this->table('billing_documents')->where('status', DocumentStatus::Draft->value);
    }

    private function drafts(): Builder
    {
        return $this->table('billing_documents')
            ->where('status', DocumentStatus::Draft->value)
            ->whereNotNull('subscription_id');
    }

    /**
     * @return list<string>
     */
    private function ids(Builder $query): array
    {
        return $query->orderBy('created_at')->orderBy('id')->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)->values()->all();
    }

    /**
     * Every row the query names, with both clocks the caller's own
     * per-document window decision needs (PR #101 review, BLOCKING B1;
     * round 2 NIT: no cutoff is applied here or above — see
     * `openSubscriptionDocuments()`'s own comment on why one would not
     * actually filter anything).
     *
     * @return list<OpenDocumentWindow>
     */
    private function windowRows(Builder $query): array
    {
        return $query->orderBy('created_at')->orderBy('id')
            ->get(['id', 'finalized_at', 'period_end'])
            ->map(fn (object $row): OpenDocumentWindow => new OpenDocumentWindow(
                id: (string) $row->id,
                // GUARDED, not trusted (PR #101 review, round 2 NIT):
                // `Carbon::parse((string) null)` is `Carbon::parse('')`,
                // which is "now" — silently, not an error — and "now" for a
                // missing `finalized_at` reads as the newest document in the
                // tenant rather than a broken row. The
                // `billing_documents_finalized_consistently` CHECK never
                // actually lets an OPEN document carry a null here; this is
                // what happens the day that constraint and this code
                // disagree, instead of nothing visible happening at all.
                finalizedAt: $row->finalized_at === null
                    ? throw new RuntimeException("Billing document {$row->id} is open with no finalized_at.")
                    : Carbon::parse((string) $row->finalized_at),
                periodEnd: $row->period_end === null
                    ? throw new RuntimeException("Billing document {$row->id} is open with no period_end.")
                    : Carbon::parse((string) $row->period_end),
            ))
            ->values()
            ->all();
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
