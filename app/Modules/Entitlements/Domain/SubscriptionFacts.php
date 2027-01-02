<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Domain;

use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;

/**
 * One subscription, reduced to what an entitlement is made of.
 *
 * A separate shape from SubscriptionRef so the resolver stays pure and
 * testable without a database: what it needs is a state, a plan key, the
 * features that plan grants and when the paid period ends — not the billing
 * anchor, the currency or the proration flag.
 */
final readonly class SubscriptionFacts
{
    /**
     * @param  array<string, int|null>  $features  key => limit, null meaning unlimited
     */
    public function __construct(
        public string $subscriptionId,
        public ?string $planKey,
        public SubscriptionState $state,
        public array $features,
        public ?Carbon $currentPeriodEnd = null,
        /**
         * The plan's id (uuid), additive alongside `$planKey` (B1, wizard
         * packet 1 review): `PlanAllowList` compares ids, never keys — a key
         * is unique only per product — and the entitlement endpoint needs
         * the id to enforce it without a second catalogue lookup of its own.
         */
        public ?string $planId = null,
        /**
         * Whether the customer has asked for this subscription to end at the
         * period boundary (Vemoa M3.4, 2026-10-23). Additive: it changes no
         * access — entitlement runs to the end of the paid period — but a
         * consuming app has to be able to say "ends on …" without asking
         * a second endpoint.
         */
        public bool $cancelAtPeriodEnd = false,
        /**
         * The units bought (the seats in force now). Null when nobody asked
         * (the unscoped answer) or when the subscription is a suite's: its
         * quantity is not the app's seat count.
         */
        public ?int $quantity = null,
    ) {}
}
