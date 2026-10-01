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
    ) {}
}
