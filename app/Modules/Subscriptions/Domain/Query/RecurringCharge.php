<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Query;

/**
 * One line of a subscription's recurring charge, as reporting needs to see it.
 *
 * Deliberately NOT the subscription: a subscription with three items carries
 * three of these, because the run rate is the sum of what is charged, not of
 * what is subscribed to. And deliberately not the price either — that belongs
 * to the catalogue, which is a different module; this carries the id and lets
 * the reader ask its owner.
 */
final readonly class RecurringCharge
{
    public function __construct(
        public string $subscriptionId,
        public string $priceId,
        public int $quantity,
        public string $state,
        public string $currency,
        public string $interval,
        public int $intervalCount,
        public bool $cancelAtPeriodEnd,
    ) {}
}
