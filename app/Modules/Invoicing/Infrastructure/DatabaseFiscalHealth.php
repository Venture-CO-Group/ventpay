<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\FiscalHealth;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentState;
use App\Modules\Invoicing\Domain\Invoicing\MismatchedFiscalDocument;
use App\Modules\Invoicing\Domain\Invoicing\StuckFiscalDocument;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;

final readonly class DatabaseFiscalHealth implements FiscalHealth
{
    public function __construct(private DatabaseManager $database) {}

    public function stuck(int $pendingAfterHours): array
    {
        $cutoff = Date::now()->subHours($pendingAfterHours);

        return $this->documents()
            ->where(fn (Builder $query) => $query
                ->whereIn('state', ['failed', 'abandoned'])
                // The age is the row's OWN, but "own" is not always
                // `created_at`: a document a person REOPENED starts a fresh
                // attempt, and `reopen()` stamps that moment onto
                // `reopened_at`. Without `greatest()` a row created a year ago
                // and reopened one minute ago would alarm again immediately —
                // the exact opposite of what reopening it was for.
                //
                // NOT `outcome_established_at` — the first round of this
                // column used it, and it was the wrong one: `claim()` nulls
                // `outcome_established_at` on EVERY attempt, deliberately (it
                // authorises exactly one send), so the very first failed
                // retry after a reopening would already read null there,
                // dropping the row straight back to `created_at` before the
                // next scheduled run even had a chance to see it as fresh.
                // `reopened_at` is written ONLY by `reopen()` and touched by
                // nothing else — `claim()` and `release()` leave it alone —
                // so it keeps saying "reopened just now" for as long as that
                // stays true, independent of how many attempts follow.
                //
                // An ordinary retry does NOT move `reopened_at` at all, so a
                // document merely failing repeatedly still ages from its true
                // `created_at`, which is the distinction the comment this one
                // replaces was protecting.
                ->orWhere(fn (Builder $pending) => $pending
                    ->where('state', 'pending')
                    ->whereRaw('greatest(created_at, coalesce(reopened_at, created_at)) < ?', [$cutoff])))
            ->select(['id', 'billing_document_id', 'billing_document_credit_id', 'kind', 'state', 'attempts', 'last_error_code'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): StuckFiscalDocument => new StuckFiscalDocument(
                id: (string) $row->id,
                billingDocumentId: (string) $row->billing_document_id,
                billingDocumentCreditId: $row->billing_document_credit_id === null ? null : (string) $row->billing_document_credit_id,
                kind: FiscalDocumentKind::from((string) $row->kind),
                state: FiscalDocumentState::from((string) $row->state),
                attempts: (int) $row->attempts,
                lastErrorCode: $row->last_error_code === null ? null : (string) $row->last_error_code,
            ))
            ->values()
            ->all();
    }

    public function mismatched(): array
    {
        return $this->documents()
            ->where('state', 'issued')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $gross) => $this->amountDisagrees($gross, 'expected_gross_minor', 'reported_gross_minor'))
                ->orWhere(fn (Builder $net) => $this->amountDisagrees($net, 'expected_net_minor', 'reported_net_minor'))
                // A total the answer carried but the adapter could not read
                // is exactly as much a reason to alarm as one it read and
                // found disagreeing — "we cannot say" is not "nothing to
                // compare".
                ->orWhere('reported_unreadable', true))
            ->select([
                'id', 'billing_document_id', 'billing_document_credit_id', 'kind',
                'expected_gross_minor', 'reported_gross_minor',
                'expected_net_minor', 'reported_net_minor',
                'reported_unreadable', 'amount_currency',
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): MismatchedFiscalDocument => new MismatchedFiscalDocument(
                id: (string) $row->id,
                billingDocumentId: (string) $row->billing_document_id,
                billingDocumentCreditId: $row->billing_document_credit_id === null ? null : (string) $row->billing_document_credit_id,
                kind: FiscalDocumentKind::from((string) $row->kind),
                expectedGrossMinor: $row->expected_gross_minor === null ? null : (int) $row->expected_gross_minor,
                reportedGrossMinor: $row->reported_gross_minor === null ? null : (int) $row->reported_gross_minor,
                expectedNetMinor: $row->expected_net_minor === null ? null : (int) $row->expected_net_minor,
                reportedNetMinor: $row->reported_net_minor === null ? null : (int) $row->reported_net_minor,
                currency: (string) $row->amount_currency,
                reportedUnreadable: (bool) $row->reported_unreadable,
            ))
            ->values()
            ->all();
    }

    public function unreportedCount(): int
    {
        return $this->documents()
            ->where('state', 'issued')
            ->whereNotNull('expected_gross_minor')
            ->whereNull('reported_gross_minor')
            ->where('reported_unreadable', false)
            ->count();
    }

    public function noExpectedAmountsCount(): int
    {
        return $this->documents()
            ->where('state', 'issued')
            ->whereNull('expected_gross_minor')
            ->count();
    }

    /**
     * One amount pair disagreeing, kind-aware.
     *
     * ABSOLUTE only for a CORRECTION: the sign a correction's negative line
     * carries at the provider is unverified (HUMAN-QUEUE #51), so a
     * correction is compared on magnitude. Nothing else has that excuse — an
     * invoice or any other kind reporting a negative total where a positive
     * one was expected is not a sign-convention question, it is a real
     * disagreement, and comparing it on magnitude would hide exactly that.
     */
    private function amountDisagrees(Builder $query, string $expectedColumn, string $reportedColumn): Builder
    {
        return $query
            ->whereNotNull($expectedColumn)
            ->whereNotNull($reportedColumn)
            ->where(fn (Builder $cmp) => $cmp
                ->where(fn (Builder $correction) => $correction
                    ->where('kind', FiscalDocumentKind::Correction->value)
                    ->whereRaw("abs({$reportedColumn}) <> abs({$expectedColumn})"))
                ->orWhere(fn (Builder $other) => $other
                    ->where('kind', '<>', FiscalDocumentKind::Correction->value)
                    ->whereColumn($reportedColumn, '<>', $expectedColumn)));
    }

    private function documents(): Builder
    {
        // No explicit tenant_id filter: row level security is the boundary
        // here, exactly as `DatabaseFiscalRecords` beside it — the caller has
        // already bound a tenant through `TenantContext`, and a second filter
        // on top would only give a false sense that the policy is optional.
        return $this->database->connection()->table('fiscal_documents');
    }
}
