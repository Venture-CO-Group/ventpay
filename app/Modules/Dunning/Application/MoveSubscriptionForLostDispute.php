<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Application;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Dunning\Domain\CurrentDocument;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Subscriptions\Domain\ConcurrentStateChange;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Subscriptions\Domain\SubscriptionStateMachine;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * HUMAN-QUEUE #96 (b), owner decision of 2026-10-01: a lost dispute's own
 * subscription consequence — `active → past_due → unpaid`, which through
 * `EntitlementResolver::accessFor()` is also the customer's entitlement
 * going to `read_only`.
 *
 * ONE PLACE FOR THE STEP LOGIC (PR #102 review, round 3): both the
 * `dispute.lost` listener's own first, synchronous attempt
 * (`DunningServiceProvider::onDisputeLost()`) and the queued retry
 * (`ApplyDisputeLost`) call this same class — never two copies of the same
 * loop drifting apart. Running it twice is harmless BY CONSTRUCTION: every
 * step re-reads the subscription's current state before deciding whether
 * there is anything left to do.
 *
 * THE OFFBOARDED CHECK LIVES HERE TOO (PR #102 review, round 4, security
 * BLOCKER): it used to live only in the listener's own, first synchronous
 * attempt — which answers for the moment the dispute was lost, not for
 * whenever a RETRY actually runs. `ApplyDisputeLost`'s own retry window is
 * up to the backoff schedule's full length, and a tenant offboarded
 * somewhere in that window — after the dispatch, before the retry fires —
 * reached `Subscriptions::transition()` with nothing stopping it, breaking
 * HUMAN-QUEUE #80 (a): every billing, dunning and admin money operation
 * freezes on an offboarded tenant. Checked HERE, both call sites ask fresh,
 * at the moment they actually attempt the step, not once at dispatch time.
 *
 * Through the machine, never around it: `active → unpaid` is not a legal
 * single step (specifikáció 9.1), so a subscription that is still active
 * moves through `past_due` first — two transitions, two audited
 * `subscription_events` rows, two `subscription.changed` events, never a
 * jump the state machine itself would refuse.
 */
final readonly class MoveSubscriptionForLostDispute
{
    public function __construct(
        private Subscriptions $subscriptions,
        private SubscriptionStateMachine $machine,
        private Tenants $tenants,
        private BillingDocuments $documents,
        private DisputeHolds $holds,
    ) {}

    /**
     * @throws ForbiddenTransition when an expired-but-unswept trial's stored
     *                             row disagrees with `Subscriptions::find()`'s own RESOLVED view
     *                             (`DatabaseSubscriptions::withTrialResolved()`) — retryable,
     *                             once the hourly sweep (`endExpiredTrials()`) has written the
     *                             stored row down.
     * @throws ConcurrentStateChange when another writer raced this read —
     *                               retryable, against whatever the row has since become.
     */
    public function handle(string $subscriptionId, string $disputeId, ?string $billingDocumentId = null): void
    {
        if ($this->tenants->isOffboarded()) {
            // HUMAN-QUEUE #80 (a). The dispute's OWN booking (the ledger
            // reversal, the fee, the `dispute.lost` event itself) already
            // went out regardless — a card network's decision is a fact
            // that happened whether or not the tenant has since left. This
            // step is different: a ventPay-side decision about what the
            // customer may still do, exactly the kind of write #80 (a)
            // already freezes.
            Log::info("A lost dispute's subscription consequence was skipped: the tenant has been offboarded.", [
                'dispute_id' => $disputeId,
                'subscription_id' => $subscriptionId,
            ]);

            return;
        }

        if ($billingDocumentId !== null && $this->isFromAnEarlierPeriod($subscriptionId, $billingDocumentId)) {
            // HUMAN-QUEUE #105 (c), owner decision 2026-10-15: a chargeback on
            // an invoice from months ago does not take the access of a
            // subscription that is paid up today. The dispute's own booking
            // and event went out regardless; this is only the access step.
            Log::info("A lost dispute on an earlier period's document does not move the subscription.", [
                'dispute_id' => $disputeId,
                'subscription_id' => $subscriptionId,
            ]);

            return;
        }

        $madeUnpaid = false;

        foreach ([SubscriptionState::PastDue, SubscriptionState::Unpaid] as $step) {
            $ref = $this->subscriptions->find($subscriptionId);
            $current = $ref->state;

            if ($current === $step) {
                continue;
            }

            if (! $this->machine->allows($current, $step)) {
                // No legal path at all from here — a cancelled subscription
                // stays cancelled, a trialing or paused one (still inside its
                // own window) is not this ladder's business to force.
                return;
            }

            try {
                $this->subscriptions->transition($subscriptionId, $step, "dispute_lost:{$disputeId}:{$step->value}");
                $madeUnpaid = $step === SubscriptionState::Unpaid;
            } catch (ForbiddenTransition $e) {
                // Told apart from a genuinely forbidden path — which the
                // pre-check above already refuses without ever reaching
                // `transition()` — by the one fact only the full ref
                // carries: a trial end that has already passed.
                if ($ref->trialEnd !== null && ! $ref->trialEnd->greaterThan(Date::now())) {
                    throw $e;
                }

                Log::info('A lost dispute found no legal step toward unpaid; not retried.', [
                    'dispute_id' => $disputeId,
                    'subscription_id' => $subscriptionId,
                    'exception' => $e::class,
                ]);

                return;
            }
        }

        // Made unpaid BY THIS DISPUTE — held on its own clock (#105 (a)(b)):
        // cancelled after `cancel_after_days` unless a person restores it with
        // a reason. Not when the ladder had already made it unpaid over
        // another document (A14 review): a restore of that hold would hand
        // back access the ladder is withholding for a debt still owed.
        if ($madeUnpaid) {
            $this->holds->hold($subscriptionId, $disputeId, $billingDocumentId);
        }
    }

    /** The rule itself lives in `CurrentDocument` (#105 (c)). */
    private function isFromAnEarlierPeriod(string $subscriptionId, string $billingDocumentId): bool
    {
        return ! CurrentDocument::is(
            $this->documents->find($billingDocumentId),
            $this->subscriptions->find($subscriptionId)->currentPeriodStart,
        );
    }
}
