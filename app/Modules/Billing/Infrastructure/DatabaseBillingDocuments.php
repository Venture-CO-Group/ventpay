<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * What can be done to a billing document after the run has written it.
 *
 * Small on purpose. Specifikáció 10.2 makes a finalised document immutable,
 * so there is no edit here and no way to reach one — a correction is a credit
 * note, which is a new document.
 */
final class DatabaseBillingDocuments implements BillingDocuments
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly Outbox $outbox,
    ) {}

    public function find(string $documentId): DocumentRef
    {
        return $this->toRef($this->row($documentId));
    }

    public function finalize(string $documentId): DocumentRef
    {
        $row = $this->row($documentId);
        $status = DocumentStatus::from((string) $row->status);

        if (! $status->isMutable()) {
            // Finalising twice would move the freeze to a second moment, and
            // the amounts are supposed to be fixed at the first.
            throw new InvalidArgumentException("Billing document {$documentId} is already {$status->value}.");
        }

        $now = Date::now();

        $this->database->connection()->transaction(function () use ($documentId, $row, $now): void {
            // Conditional on the status we decided from: a void arriving in
            // between would otherwise be overwritten by an open, and a voided
            // document would come back to life owing money.
            $moved = $this->documents()
                ->where('id', $documentId)
                ->where('status', DocumentStatus::Draft->value)
                ->update([
                    'status' => DocumentStatus::Open->value,
                    'finalized_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new InvalidArgumentException("Billing document {$documentId} moved before it could be finalised.");
            }

            $this->audit->record(
                action: 'billing_document.finalized',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: [
                    'subscription_id' => (string) $row->subscription_id,
                    'total_minor' => (int) $row->total_minor,
                    'currency' => (string) $row->currency,
                ],
            );

            $this->outbox->record(new OutboxEvent('billing_document.finalized', [
                'billing_document_id' => $documentId,
                'subscription_id' => (string) $row->subscription_id,
                'customer_id' => (string) $row->customer_id,
                'total_minor' => (int) $row->total_minor,
                'currency' => (string) $row->currency,
            ]));
        });

        return $this->find($documentId);
    }

    public function void(string $documentId, string $reason): DocumentRef
    {
        $row = $this->row($documentId);
        $status = DocumentStatus::from((string) $row->status);

        if ($status === DocumentStatus::Draft) {
            // Nothing has been issued, so there is nothing to reverse. A draft
            // that should not exist is a run that should be fixed, not a void
            // that leaves a permanent record of an issue that never happened.
            throw new InvalidArgumentException(
                "Billing document {$documentId} is still a draft, so there is nothing to void."
            );
        }

        if ($status === DocumentStatus::Void) {
            throw new InvalidArgumentException("Billing document {$documentId} is already void.");
        }

        if (trim($reason) === '') {
            throw new InvalidArgumentException('Voiding a billing document needs a reason.');
        }

        $now = Date::now();

        $this->database->connection()->transaction(function () use ($documentId, $row, $status, $reason, $now): void {
            $moved = $this->documents()
                ->where('id', $documentId)
                ->where('status', $status->value)
                ->update([
                    'status' => DocumentStatus::Void->value,
                    'voided_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new InvalidArgumentException("Billing document {$documentId} moved before it could be voided.");
            }

            $this->audit->record(
                action: 'billing_document.voided',
                resourceType: 'billing_document',
                resourceId: $documentId,
                actor: $this->actors->actor(),
                changes: ['reason' => $reason, 'was' => $status->value],
            );

            // The ledger is asked, not called: its entries are append-only and
            // a reversal that half-happened is worse than one that has not
            // happened yet. The outbox is what makes "worse" impossible.
            $this->outbox->record(new OutboxEvent('billing_document.voided', [
                'billing_document_id' => $documentId,
                'subscription_id' => (string) $row->subscription_id,
                'reason' => $reason,
                'total_minor' => (int) $row->total_minor,
                'currency' => (string) $row->currency,
            ]));
        });

        return $this->find($documentId);
    }

    private function row(string $documentId): object
    {
        $row = $this->documents()->where('id', $documentId)->first();

        if ($row === null) {
            // "Not in this tenant" reads the same as "does not exist", which
            // is what row level security makes true rather than polite.
            throw new InvalidArgumentException("No billing document {$documentId} in this tenant.");
        }

        return $row;
    }

    private function toRef(object $row): DocumentRef
    {
        $currency = $this->currencies->get((string) $row->currency);

        return new DocumentRef(
            id: (string) $row->id,
            subscriptionId: (string) $row->subscription_id,
            customerId: (string) $row->customer_id,
            status: DocumentStatus::from((string) $row->status),
            periodStart: Carbon::parse((string) $row->period_start),
            periodEnd: Carbon::parse((string) $row->period_end),
            subtotal: Money::of((int) $row->subtotal_minor, $currency),
            discount: Money::of((int) $row->discount_minor, $currency),
            tax: Money::of((int) $row->tax_minor, $currency),
            total: Money::of((int) $row->total_minor, $currency),
            finalizedAt: $row->finalized_at === null ? null : Carbon::parse((string) $row->finalized_at),
            voidedAt: $row->voided_at === null ? null : Carbon::parse((string) $row->voided_at),
        );
    }

    private function documents(): Builder
    {
        return $this->database->connection()->table('billing_documents');
    }
}
