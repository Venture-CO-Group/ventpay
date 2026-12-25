<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Providers;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Dunning\Application\ApplyDisputeLost;
use App\Modules\Dunning\Application\MoveSubscriptionForLostDispute;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\Contracts\DunningFunnelQuery;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Dunning\Domain\DunningCustomerNotice;
use App\Modules\Dunning\Infrastructure\DatabaseDisputeHolds;
use App\Modules\Dunning\Infrastructure\DatabaseDunningBrowse;
use App\Modules\Dunning\Infrastructure\DatabaseDunningFunnelQuery;
use App\Modules\Dunning\Infrastructure\DatabaseDunningProcesses;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dunning module — Retry schedules, campaigns and grace periods. Sends no mail itself (ventMail).
 */
final class DunningServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        // Its customer notifications go into Platform's catalogue (U10).
        $this->app->singleton(DunningCustomerNotice::class);
        $this->app->tag([DunningCustomerNotice::class], 'ventpay.notifications');
    }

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
     *
     * `dispute.lost` (HUMAN-QUEUE #96 b, PR #102 review, design SHOULD
     * accepted 2026-10-02) belongs here for the same reason: this module
     * already owns the `past_due → unpaid` ladder, and Payments must not know
     * that anybody reacts to a lost dispute either.
     */
    private function followPayments(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->tenantId === null) {
                return;
            }

            if ($event->name === 'dispute.lost') {
                $this->onDisputeLost($event);

                return;
            }

            if ($event->name === 'card_update_link.used') {
                // M7.6: a new card through the hosted link — ask again.
                $subscriptionId = $event->payload['subscription_id'] ?? null;

                if (is_string($subscriptionId)) {
                    $this->app->make(TenantContext::class)->runFor(
                        $event->tenantId,
                        fn () => $this->app->make(DunningProcesses::class)->resumeAfterCardUpdate($subscriptionId),
                        $event->mode ?? $this->app->make(TenantContext::class)->mode(),
                    );
                }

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
     * HUMAN-QUEUE #96 (b), owner decision of 2026-10-01: a lost dispute moves
     * the disputed payment's own subscription to `unpaid` — and, through it
     * (`EntitlementResolver::accessFor()`), the customer's entitlement to
     * `read_only`. The step logic itself — INCLUDING the offboarded-tenant
     * check (PR #102 review, round 4, security BLOCKER: a check only here
     * would answer for the moment the dispute was lost, not for whenever
     * `ApplyDisputeLost`'s own retry actually runs) — lives in
     * `MoveSubscriptionForLostDispute`, shared with the retry job below;
     * never two copies of the same loop, and never two copies of the same
     * guard either.
     *
     * THIS LISTENER NEVER THROWS (PR #102 review, round 3 — a shared SHOULD
     * from both reviewers, correcting this packet's second attempt, which
     * rethrew a retryable exception and let it escape). `RelayOutbox::drain()`
     * dispatches EVERY listener registered for an event in one call
     * (`Dispatcher::dispatch()`), and stops at the first one that throws —
     * so a retryable case here used to hold back the SAME `dispute.lost`
     * delivery's OTHER listeners behind this module's own problem:
     *
     * - the ledger was safe only by the accident of `bootstrap/providers.php`
     *   booting `LedgerServiceProvider` before this one — nothing pinned that
     *   down, and a reordering would have silently delayed the ledger
     *   reversal too;
     * - Entitlements' cache invalidation and the webhook fan-out to family
     *   apps both boot AFTER this module, so neither ran AT ALL while this
     *   listener kept throwing — the consuming app's webhook would have
     *   waited up to the relay's own ~32-hour retry ceiling, and not gone
     *   out at all once that ran out and the event was dead-lettered.
     *
     * A retryable case now dispatches `ApplyDisputeLost` — its OWN queue, its
     * OWN backoff (`ventpay.dunning.dispute_lost_retry`, ~2 h 51 m end to
     * end, comfortably past the hourly trial sweep) — and returns normally.
     * The `dispute.lost` event itself is published on this very pass,
     * exactly as if nothing had gone wrong on the subscription side, because
     * as far as every OTHER listener is concerned, nothing did.
     */
    private function onDisputeLost(OutboxEvent $event): void
    {
        $disputeId = $event->payload['dispute_id'] ?? null;
        $documentId = $event->payload['billing_document_id'] ?? null;

        if (! is_string($disputeId) || ! is_string($documentId)) {
            return;
        }

        $subscriptionId = $this->app->make(BillingDocuments::class)->find($documentId)->subscriptionId;

        if ($subscriptionId === null) {
            // The disputed payment belongs to no subscription — a token
            // package order, or another one-off document. There is nothing
            // for the ladder to move; the event is the whole consequence.
            return;
        }

        try {
            $this->app->make(MoveSubscriptionForLostDispute::class)->handle($subscriptionId, $disputeId, $documentId);
        } catch (Throwable $e) {
            // ForbiddenTransition (an expired-but-unswept trial's stored row)
            // and ConcurrentStateChange (a genuine race with another writer)
            // are the known, expected shapes — queued away for the job's own
            // retry, which is exactly what this is for either way. Anything
            // else is a surprise, caught by the same wide net rather than
            // left to rethrow: a bug in this listener must not be able to
            // hold back the ledger, Entitlements or the webhook fan-out
            // either (see this method's own docblock), and the job's
            // `failed()` is what raises the alarm if retrying never helps.
            Log::warning("A lost dispute's subscription step needs a retry; queued away from the outbox relay.", [
                'dispute_id' => $disputeId,
                'subscription_id' => $subscriptionId,
                'exception' => $e::class,
            ]);

            ApplyDisputeLost::dispatch($event->tenantId, $disputeId, $subscriptionId, $event->mode ?? $this->app->make(TenantContext::class)->mode(), $documentId);
        }
    }

    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            DunningBrowse::class => DatabaseDunningBrowse::class,
            DunningFunnelQuery::class => DatabaseDunningFunnelQuery::class,
            DunningProcesses::class => DatabaseDunningProcesses::class,
            DisputeHolds::class => DatabaseDisputeHolds::class,
        ];
    }
}
