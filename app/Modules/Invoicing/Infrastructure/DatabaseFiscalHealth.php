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
                // The age is the row's OWN: a pending document that has been
                // retried for a day is exactly as stuck as one that has sat
                // untouched, and `created_at` says how long it has existed
                // rather than how recently something last happened to it.
                ->orWhere(fn (Builder $pending) => $pending
                    ->where('state', 'pending')
                    ->where('created_at', '<', $cutoff)))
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
                // GROSS disagreeing is the obvious case. But the gross adding
                // up is not the same statement as the split being right: the
                // actual worry #62 (c) exists for is the apportioned VAT
                // drifting by a minor unit while the gross still happens to
                // sum correctly — invisible to a gross-only comparison, so
                // NET is checked independently and either is enough to alarm.
                //
                // ABSOLUTE values throughout: the sign a correction's negative
                // line carries at the provider is unverified (HUMAN-QUEUE
                // #51) — this compares magnitudes, which is what "the same
                // document" means regardless of which convention
                // `szamlanetto`/`szamlabrutto` turn out to follow.
                ->where(fn (Builder $gross) => $gross
                    ->whereNotNull('expected_gross_minor')
                    ->whereNotNull('reported_gross_minor')
                    ->whereRaw('abs(reported_gross_minor) <> abs(expected_gross_minor)'))
                ->orWhere(fn (Builder $net) => $net
                    ->whereNotNull('expected_net_minor')
                    ->whereNotNull('reported_net_minor')
                    ->whereRaw('abs(reported_net_minor) <> abs(expected_net_minor)')))
            ->select([
                'id', 'billing_document_id', 'billing_document_credit_id', 'kind',
                'expected_gross_minor', 'reported_gross_minor',
                'expected_net_minor', 'reported_net_minor',
                'amount_currency',
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): MismatchedFiscalDocument => new MismatchedFiscalDocument(
                id: (string) $row->id,
                billingDocumentId: (string) $row->billing_document_id,
                billingDocumentCreditId: $row->billing_document_credit_id === null ? null : (string) $row->billing_document_credit_id,
                kind: FiscalDocumentKind::from((string) $row->kind),
                expectedGrossMinor: (int) $row->expected_gross_minor,
                reportedGrossMinor: (int) $row->reported_gross_minor,
                expectedNetMinor: $row->expected_net_minor === null ? null : (int) $row->expected_net_minor,
                reportedNetMinor: $row->reported_net_minor === null ? null : (int) $row->reported_net_minor,
                currency: (string) $row->amount_currency,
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
            ->count();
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
