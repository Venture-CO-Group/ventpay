<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Providers;

use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Dunning\Infrastructure\DatabaseDunningBrowse;
use App\Modules\Dunning\Infrastructure\DatabaseDunningProcesses;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;

/**
 * Dunning module — Retry schedules, campaigns and grace periods. Sends no mail itself (ventMail).
 */
final class DunningServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        $this->followPayments();
    }

    /**
     * Specifikáció 15: dunning starts from what Payments reports.
     *
     * A listener rather than a call from Payments, for the same reason the
     * ledger listens: Payments has no business knowing that anybody chases
     * unpaid invoices, and the day dunning is switched off nothing in Payments
     * changes.
     */
    private function followPayments(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->tenantId === null) {
                return;
            }

            $documentId = $event->payload['billing_document_id'] ?? null;

            if (! is_string($documentId)) {
                return;
            }

            $processes = $this->app->make(DunningProcesses::class);

            match ($event->name) {
                'payment.failed' => $this->onFailure($processes, $event, $documentId),
                'payment.succeeded' => $processes->recordPayment($documentId),
                default => null,
            };
        });
    }

    private function onFailure(DunningProcesses $processes, OutboxEvent $event, string $documentId): void
    {
        $customerId = $event->payload['customer_id'] ?? null;
        $failureCode = $event->payload['failure_code'] ?? null;

        if (! is_string($customerId)) {
            // Without a customer there is nobody to chase, and guessing one
            // from the document would be this module reading another's table.
            return;
        }

        $paymentId = $event->payload['payment_id'] ?? null;

        $processes->recordFailure(
            $documentId,
            $customerId,
            is_string($failureCode) ? $failureCode : null,
            is_string($paymentId) ? $paymentId : null,
        );
    }

    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            DunningBrowse::class => DatabaseDunningBrowse::class,
            DunningProcesses::class => DatabaseDunningProcesses::class,
        ];
    }
}
