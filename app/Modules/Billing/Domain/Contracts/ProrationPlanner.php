<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Subscriptions\Domain\Period;

/**
 * What a mid-period change costs — before it happens, and after.
 *
 * Both questions go through this one object, because the specification's
 * requirement is that the preview and the invoice cannot disagree. Two code
 * paths agree until the day they do not, and the customer will have been shown
 * whichever was cheaper.
 */
interface ProrationPlanner
{
    /**
     * What changing to this plan version right now would cost.
     */
    public function preview(string $subscriptionId, string $planVersionId, ?int $quantity = null): ProrationResult;

    /**
     * The same figures for a change that has already been recorded — read
     * back from the subscription's phases, which is what the billing run will
     * do when it makes the document.
     */
    public function forRecordedChange(string $subscriptionId, ?Period $period = null): ProrationResult;

    /**
     * How many live discounts the subscription has.
     *
     * Proration is computed from the catalogue's list price, because
     * specifikáció 10.3 puts the discount on its own document line rather
     * than into the unit price — composing the two is the billing run's job.
     * The API says which basis its amounts are on so that a consumer cannot
     * present a list-price figure as the amount the customer will be charged.
     */
    public function liveDiscountCount(string $subscriptionId): int;
}
