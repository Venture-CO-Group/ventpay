<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Providers;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Dunning\Infrastructure\DatabaseDunningBrowse;
use App\Modules\Dunning\Infrastructure\DatabaseDunningProcesses;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Subscriptions\Domain\ConcurrentStateChange;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Subscriptions\Domain\SubscriptionStateMachine;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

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
     *
     * `dispute.lost` (HUMAN-QUEUE #96 b, PR #102 review, design SHOULD
     * accepted 2026-10-02) belongs here for the same reason: this module
     * already owns the `past_due → unpaid` ladder, and Payments must not know
     * that anybody reacts to a lost dispute either — a failure on this side
     * must never reach back into the dispute's own, already-committed
     * transaction.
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
     * `read_only`. Nothing here writes an entitlement directly; nothing here
     * is a parallel truth to the ladder `RunDunning::moveTo()` already walks —
     * both go through the same `Subscriptions::transition()`, guarded by the
     * same `SubscriptionStateMachine`.
     *
     * DECOUPLED FROM THE DISPUTE'S OWN TRANSACTION (PR #102 review, design
     * SHOULD accepted 2026-10-02): this runs from the outbox relay, after
     * `dispute.lost` is already committed — the ledger reversal, the fee and
     * the event itself. A failure here (below) never reaches back into that:
     * the relay's own retry schedule (`ventpay.outbox.retry_minutes`) is what
     * retries this listener, never the dispute.
     *
     * IDEMPOTENT ON THE DISPUTE: each step's reason names the causing
     * dispute, `dispute_lost:{disputeId}:{step}`, but what actually stops a
     * repeat is the SUBSCRIPTION's own state, read fresh before every step —
     * a second lost dispute on a subscription already `unpaid` finds nothing
     * left to move, and a replayed `dispute.lost` (the relay's own "once per
     * event" claim already makes this rare, but the listener does not lean on
     * that alone) is exactly the same case.
     *
     * `Subscriptions::find()` is asked, not the raw row — there is no other
     * way to ask through the Domain contract, and for a `paused` subscription
     * that is the honest answer too: `paused` has no path to `past_due`, the
     * pre-check says so, and nothing is attempted.
     *
     * An EXPIRED, UNSWEPT TRIAL is a sharper case, found in the PR #102
     * review: `find()`'s own answer is the RESOLVED view
     * (`DatabaseSubscriptions::withTrialResolved()`), which already reports
     * `active` once `trial_end` has passed — before the hourly sweep
     * (`endExpiredTrials()`) has written that down. The pre-check below sees
     * `active` and allows the step; `transition()` itself then decides on the
     * STORED row, still `trialing`, and throws `ForbiddenTransition` before
     * anything is written.
     *
     * RETHROWN here too (owner feedback on the PR #102 review, correcting
     * this packet's first attempt, which logged and swallowed it): the sweep
     * runs hourly, and swallowing the exception loses the dispute's
     * subscription consequence FOR GOOD in the window between the trial's
     * own end and the next sweep — nothing else ever asks again. The relay's
     * retry schedule (`ventpay.outbox.retry_minutes`: 1 m, 5 m, 30 m, 2 h,
     * 6 h, 24 h) comfortably outlasts one hourly tick, so the SAME event
     * reaches this listener again once the sweep has genuinely written
     * `active` down — at which point the step simply succeeds. Told apart
     * from a truly forbidden path — `paused`, a real `trialing` still inside
     * its window, `canceled` — by the one fact only the full ref carries: a
     * trial end that has already passed. Those other paths never reach this
     * catch at all; the pre-check above already refuses them without
     * attempting `transition()`.
     *
     * A real `ConcurrentStateChange` — another writer moving the row in the
     * narrower window between this read and the write a moment later — is
     * the same shape of fix for a different reason: the relay's retry asks
     * again against whatever the row has since become.
     */
    private function onDisputeLost(OutboxEvent $event): void
    {
        $disputeId = $event->payload['dispute_id'] ?? null;
        $documentId = $event->payload['billing_document_id'] ?? null;

        if (! is_string($disputeId) || ! is_string($documentId)) {
            return;
        }

        if ($this->app->make(Tenants::class)->isOffboarded()) {
            // HUMAN-QUEUE #80 (a): every billing, dunning and admin money
            // operation freezes on an offboarded tenant. Moving a
            // subscription on this module's own ladder is exactly that kind
            // of write — the dispute's OWN booking (the ledger reversal, the
            // fee, this very event) already went out regardless, because the
            // card network's decision is a fact that happened whether or not
            // the tenant has since left.
            Log::info("A lost dispute's subscription consequence was skipped: the tenant has been offboarded.", [
                'dispute_id' => $disputeId,
            ]);

            return;
        }

        $subscriptionId = $this->app->make(BillingDocuments::class)->find($documentId)->subscriptionId;

        if ($subscriptionId === null) {
            // The disputed payment belongs to no subscription — a token
            // package order, or another one-off document. There is nothing
            // for the ladder to move; the event is the whole consequence.
            return;
        }

        $subscriptions = $this->app->make(Subscriptions::class);
        $machine = $this->app->make(SubscriptionStateMachine::class);

        foreach ([SubscriptionState::PastDue, SubscriptionState::Unpaid] as $step) {
            $ref = $subscriptions->find($subscriptionId);
            $current = $ref->state;

            if ($current === $step) {
                continue;
            }

            if (! $machine->allows($current, $step)) {
                // No legal path at all from here — a cancelled subscription
                // stays cancelled, a trialing or paused one is not this
                // listener's business to force onto the ladder.
                return;
            }

            try {
                $subscriptions->transition($subscriptionId, $step, "dispute_lost:{$disputeId}:{$step->value}");
            } catch (ForbiddenTransition $e) {
                // Owner feedback on the PR #102 review: swallowing this one
                // loses the consequence FOR GOOD in the window between a
                // trial expiring and the hourly sweep running — and that
                // window is exactly what put the pre-check's "allowed" and
                // `transition()`'s own refusal at odds in the first place.
                // Told apart from a genuinely forbidden path (which the
                // pre-check above already refuses without ever reaching
                // here) by the one fact only the full ref carries: a trial
                // end that has already passed. RETHROWN, same as a
                // concurrent change — the relay's retry is what gives the
                // sweep time to run, and asks again once it has.
                if ($ref->trialEnd !== null && ! $ref->trialEnd->greaterThan(Date::now())) {
                    Log::warning("A lost dispute's subscription step met an expired, unswept trial; the outbox relay will retry after the next sweep.", [
                        'dispute_id' => $disputeId,
                        'subscription_id' => $subscriptionId,
                    ]);

                    throw $e;
                }

                Log::info('A lost dispute found no legal step toward unpaid; not retried.', [
                    'dispute_id' => $disputeId,
                    'subscription_id' => $subscriptionId,
                    'exception' => $e::class,
                ]);

                return;
            } catch (ConcurrentStateChange $e) {
                Log::warning("A lost dispute's subscription step raced another writer; the outbox relay will retry.", [
                    'dispute_id' => $disputeId,
                    'subscription_id' => $subscriptionId,
                    'exception' => $e::class,
                ]);

                throw $e;
            }
        }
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
