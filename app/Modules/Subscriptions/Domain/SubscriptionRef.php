<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use Illuminate\Support\Carbon;

/**
 * A subscription as the rest of the system sees it.
 */
final readonly class SubscriptionRef
{
    public function __construct(
        public string $id,
        public string $customerId,
        public string $planVersionId,
        public SubscriptionState $state,
        public string $currency,
        // The billing interval is part of what the subscription is, and every
        // caller that prices it needs it — asking the table again from another
        // module is how a boundary gets crossed.
        public string $billingInterval,
        public int $intervalCount,
        public Carbon $anchorAt,
        public Carbon $currentPeriodStart,
        public Carbon $currentPeriodEnd,
        public ?Carbon $trialEnd = null,
        public bool $cancelAtPeriodEnd = false,
        public ?Carbon $endedAt = null,
    ) {}
}
