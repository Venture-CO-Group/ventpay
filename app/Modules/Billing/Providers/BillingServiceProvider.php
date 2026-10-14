<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Application\SubscriptionCheckouts;
use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Billing\Domain\Contracts\BillingCycleDocuments;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Infrastructure\DatabaseBillingCycleDocuments;
use App\Modules\Billing\Infrastructure\DatabaseBillingDocumentBrowse;
use App\Modules\Billing\Infrastructure\DatabaseBillingDocuments;
use App\Modules\Billing\Infrastructure\DatabaseBillingRun;
use App\Modules\Billing\Infrastructure\DatabaseTokenPackageDocuments;
use App\Modules\Billing\Infrastructure\PhaseProrationPlanner;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * Billing module — Billing runs, billing documents, lines and discount application.
 */
final class BillingServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            ProrationPlanner::class => PhaseProrationPlanner::class,
            BillingRun::class => DatabaseBillingRun::class,
            BillingDocumentBrowse::class => DatabaseBillingDocumentBrowse::class,
            BillingDocuments::class => DatabaseBillingDocuments::class,
            TokenPackageDocuments::class => DatabaseTokenPackageDocuments::class,
            BillingCycleDocuments::class => DatabaseBillingCycleDocuments::class,
        ];
    }

    public function boot(): void
    {
        parent::boot();

        $this->creditPaidTokenOrders();
        $this->activateCheckedOutSubscriptions();
    }

    /**
     * A subscription started on the hosted card page becomes active when the
     * provider confirms the card (HUMAN-QUEUE #119). Synchronous for the same
     * reason as the credit below: a throw leaves the event undelivered and
     * the relay retries it, and the activation is idempotent.
     */
    private function activateCheckedOutSubscriptions(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'checkout.completed' || ! is_string($event->tenantId)) {
                return;
            }

            $checkoutId = $event->payload['checkout_id'] ?? null;
            $clientReference = $event->payload['client_reference'] ?? null;

            if (! is_string($checkoutId) || ! is_string($clientReference)) {
                return;
            }

            $this->app->make(TenantContext::class)->runFor(
                $event->tenantId,
                fn () => $this->app->make(SubscriptionCheckouts::class)->complete($checkoutId, $clientReference),
                $event->mode ?? $this->app->make(TenantContext::class)->mode(),
            );
        });
    }

    /**
     * Tokens reach the wallet when the money does (M6.4b): a token package's
     * document marked paid credits the lot, at its net value.
     *
     * Synchronous, like the ledger's listener: a throw leaves the event
     * undelivered and the relay retries it with the payload intact, and the
     * credit is idempotent on the document — sent to a queue, a failure would
     * live in a failed job with the money taken and no tokens given.
     */
    private function creditPaidTokenOrders(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'billing_document.paid' || ($event->payload['source'] ?? null) !== 'token_package') {
                return;
            }

            $documentId = $event->payload['billing_document_id'] ?? null;

            if (! is_string($documentId) || ! is_string($event->tenantId)) {
                return;
            }

            $paidAt = $event->payload['occurred_at'] ?? $event->occurredAt;

            $this->app->make(TenantContext::class)->runFor(
                $event->tenantId,
                fn () => $this->app->make(TokenPackageOrders::class)->creditTokens(
                    $documentId,
                    is_string($paidAt) ? Carbon::parse($paidAt) : null,
                ),
                $event->mode ?? $this->app->make(TenantContext::class)->mode(),
            );
        });
    }
}
