<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Application;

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
    public function handle(string $subscriptionId, string $disputeId): void
    {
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
    }
}
