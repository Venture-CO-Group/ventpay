<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingCycleDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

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

    public function awaitingTaxReview(): array
    {
        return $this->ids($this->table('billing_documents')
            ->where('status', DocumentStatus::Draft->value)
            ->whereNotNull('tax_review_reason'));
    }

    public function reassessTax(string $documentId): bool
    {
        return (bool) $this->database->connection()->transaction(function () use ($documentId): bool {
            // Held, and re-checked under the lock: two cycles reassessing the
            // same draft would otherwise both record a determination, and the
            // second would hit the one-per-document index mid-transaction.
            $row = $this->table('billing_documents')->where('id', $documentId)->lockForUpdate()->first();

            if ($row === null || $row->status !== DocumentStatus::Draft->value || $row->tax_review_reason === null) {
                return false;
            }

            $currency = $this->currencies->get((string) $row->currency);

            $lines = $this->table('billing_document_lines')
                ->where('billing_document_id', $documentId)
                ->orderBy('line_number')
                ->get(['id', 'amount_minor', 'tax_point_at'])
                ->values();

            $assessed = $this->tax->assess(
                (string) $row->customer_id,
                Money::of((int) $row->subtotal_minor, $currency),
                $lines->map(fn (object $line): array => [
                    'amount' => Money::of((int) $line->amount_minor, $currency),
                    'tax_point_at' => Carbon::parse((string) $line->tax_point_at),
                ])->all(),
                Carbon::parse((string) $row->period_end),
            );

            $now = Date::now();

            if ($assessed->decision === null) {
                if ($assessed->reviewReason !== $row->tax_review_reason) {
                    // Still undecidable, for a different reason now — the one
                    // a person reads should be the current one.
                    $this->table('billing_documents')->where('id', $documentId)->update([
                        'tax_review_reason' => $assessed->reviewReason,
                        'updated_at' => $now,
                    ]);
                }

                return false;
            }

            foreach ($lines as $index => $line) {
                $this->table('billing_document_lines')->where('id', $line->id)->update([
                    'tax_rate_id' => $assessed->decision->taxRateId,
                    'tax_amount_minor' => $assessed->lineTax($index),
                    'updated_at' => $now,
                ]);
            }

            $total = (int) $row->subtotal_minor + (int) $row->discount_minor + $assessed->tax->amountMinor;

            $this->table('billing_documents')->where('id', $documentId)->update([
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
                    'previous_review_reason' => (string) $row->tax_review_reason,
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
        return $this->ids($this->table('billing_documents')
            ->where('status', DocumentStatus::Draft->value)
            ->whereNull('tax_review_reason')
            ->whereNotNull('subscription_id'));
    }

    public function openFinalizedSince(Carbon $since): array
    {
        return $this->ids($this->table('billing_documents')
            ->where('status', DocumentStatus::Open->value)
            ->whereNotNull('subscription_id')
            ->where('finalized_at', '>=', $since));
    }

    /**
     * @return list<string>
     */
    private function ids(Builder $query): array
    {
        return $query->orderBy('created_at')->orderBy('id')->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)->values()->all();
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
