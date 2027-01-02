<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Domain;

use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;

/**
 * Subscriptions in, one answer out (specifikáció 15.2–15.3).
 *
 * Pure on purpose: the same facts always produce the same snapshot, including
 * the etag. That is what makes the cache safe — a cached answer and a freshly
 * computed one cannot disagree — and what makes "has this changed?" a
 * comparison rather than a guess.
 *
 * Several concurrent PAID subscriptions for one customer are not a supported
 * model: one of them wins and the other's features are not merged. Merging
 * would be the right answer if the model were supported, and the place to
 * decide that is the catalogue and Subscriptions, not here — a resolver that
 * silently unions two plans makes "what am I paying for" unanswerable.
 *
 * What a customer CAN hold is a mixture of live and dead ones, and then the
 * answer is the one that grants MORE. Locking somebody out because their old cancelled
 * subscription happened to be read first is the kind of bug that reaches
 * support as "the app says I have no plan" while the invoice is paid.
 */
final class EntitlementResolver
{
    /**
     * @param  list<SubscriptionFacts>  $subscriptions  already narrowed to
     *                                                  `$product` when one is given
     */
    public function resolve(string $customerId, array $subscriptions, ?string $product = null, bool $livemode = false): EntitlementSnapshot
    {
        $best = null;

        foreach ($subscriptions as $facts) {
            if ($best === null || $this->isBetter($facts, $best)) {
                $best = $facts;
            }
        }

        if ($best === null) {
            // No subscription is an answer, not an error: the question "what
            // may this customer do" has the answer "nothing". A 404 would make
            // the consuming app treat absence as a failure, and it could not
            // tell that apart from ventPay being down — which is exactly the
            // distinction the fail-open rule rests on.
            return $this->snapshot($customerId, null, 'none', EntitlementAccess::Revoked, [], null, null, false, $product, $livemode);
        }

        return $this->snapshot(
            $customerId,
            $best->planKey,
            $best->state->value,
            self::accessFor($best->state),
            $best->features,
            $best->currentPeriodEnd,
            $best->planId,
            // Only while it still grants something: a cancelled or expired
            // subscription has no renewal left to switch off.
            $best->cancelAtPeriodEnd && ! $best->state->isTerminal(),
            $product,
            $livemode,
            $best->quantity,
        );
    }

    /**
     * The ladder of specifikáció 15.2, as a total function.
     *
     * `match` without a default: a new subscription state has to be given an
     * answer here rather than falling into one. The dangerous default is
     * `Full` — a state nobody mapped would hand out the paid product.
     */
    public static function accessFor(SubscriptionState $state): EntitlementAccess
    {
        return match ($state) {
            // Paying, or within the grace the specification grants: a customer
            // whose card failed this morning keeps working today.
            SubscriptionState::Active,
            SubscriptionState::Trialing,
            SubscriptionState::PastDue => EntitlementAccess::Full,

            // Their data stays readable. It is theirs, and a billing dispute
            // is not a reason to hold it hostage.
            SubscriptionState::Unpaid,
            SubscriptionState::Paused => EntitlementAccess::ReadOnly,

            // Nothing — but the data is kept for the retention period, so a
            // customer who comes back finds their work where they left it.
            SubscriptionState::Canceled,
            SubscriptionState::Incomplete,
            SubscriptionState::IncompleteExpired => EntitlementAccess::Revoked,
        };
    }

    private function isBetter(SubscriptionFacts $candidate, SubscriptionFacts $current): bool
    {
        $rank = [
            EntitlementAccess::Revoked->value => 0,
            EntitlementAccess::ReadOnly->value => 1,
            EntitlementAccess::Full->value => 2,
        ];

        $candidateRank = $rank[self::accessFor($candidate->state)->value];
        $currentRank = $rank[self::accessFor($current->state)->value];

        if ($candidateRank !== $currentRank) {
            return $candidateRank > $currentRank;
        }

        // Same access, and a trial is not the equal of a paid subscription.
        // Without this a trialing enterprise plan beat an active pro one and
        // handed out the bigger feature set with the trial's end date as
        // `valid_until` — which the consuming app then caches until.
        $candidatePaid = $candidate->state !== SubscriptionState::Trialing;
        $currentPaid = $current->state !== SubscriptionState::Trialing;

        if ($candidatePaid !== $currentPaid) {
            return $candidatePaid;
        }

        // Then the one that lasts longer, and finally the id. Anything less
        // would make the answer depend on row order, and the consuming app
        // would see the entitlement flip between two equally true readings.
        $candidateEnd = $candidate->currentPeriodEnd?->getTimestamp() ?? 0;
        $currentEnd = $current->currentPeriodEnd?->getTimestamp() ?? 0;

        if ($candidateEnd !== $currentEnd) {
            return $candidateEnd > $currentEnd;
        }

        return $candidate->subscriptionId > $current->subscriptionId;
    }

    /**
     * @param  array<string, int|null>  $features
     */
    private function snapshot(
        string $customerId,
        ?string $plan,
        string $status,
        EntitlementAccess $access,
        array $features,
        ?Carbon $validUntil,
        ?string $planId,
        bool $cancelAtPeriodEnd,
        ?string $product,
        bool $livemode,
        ?int $quantity = null,
    ): EntitlementSnapshot {
        if ($access === EntitlementAccess::Revoked) {
            // A revoked entitlement grants nothing, so it lists nothing. The
            // database refuses the other shape too, and it is right to: a row
            // saying "revoked, fifty projects" is read by the first consumer
            // that looks at features without checking access — and that
            // consumer is not wrong to expect the two to agree.
            $features = [];
            $quantity = null;
        }

        // Sorted before hashing: two queries can return the same features in a
        // different order, and an etag that moved with the order would have
        // every consumer refetching on every call — and the real change would
        // be lost in the noise.
        ksort($features);

        $parts = [
            $plan,
            $status,
            $access->value,
            $features,
            $validUntil?->toIso8601String(),
        ];

        // Hashed only when set (Vemoa M3.4): every snapshot that is not
        // ending keeps the etag it had before the field existed, so adding
        // it publishes no `entitlement.changed` for anybody — and a
        // cancellation, or taking one back, is a new etag, a new version and
        // one event.
        if ($cancelAtPeriodEnd) {
            $parts[] = 'cancel_at_period_end';
        }

        // Likewise only for a product-scoped answer: these values are returned
        // there, two products must never share an etag, and a seat change
        // must not answer 304.
        if ($product !== null) {
            $parts[] = ['product' => $product, 'livemode' => $livemode, 'quantity' => $quantity];
        }

        $etag = hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));

        return new EntitlementSnapshot(
            customerId: $customerId,
            plan: $plan,
            status: $status,
            access: $access,
            features: $features,
            validUntil: $validUntil,
            etag: $etag,
            // Not part of the etag: it is the id of the very plan `$plan`
            // already names, never an independent fact that could change
            // without the key also changing.
            planId: $planId,
            cancelAtPeriodEnd: $cancelAtPeriodEnd,
            product: $product,
            livemode: $livemode,
            quantity: $quantity,
        );
    }
}
