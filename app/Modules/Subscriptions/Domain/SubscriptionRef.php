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
        /**
         * Where the period that just closed began, or null in the first one.
         *
         * Stored rather than derived from the anchor: derivation is only right
         * while every period is the same length, and a pause makes one longer.
         */
        public ?Carbon $previousPeriodStart,
        public Carbon $currentPeriodStart,
        public Carbon $currentPeriodEnd,
        public ?Carbon $trialEnd = null,
        public bool $cancelAtPeriodEnd = false,
        public ?Carbon $endedAt = null,
        public ?Carbon $billedThrough = null,
        /**
         * The start of the period whose fee was billed in advance, or null
         * (HUMAN-QUEUE #119 (a)).
         */
        public ?Carbon $advanceBilledPeriodStart = null,
        /**
         * When the customer asked to cancel — at the boundary or at once — or
         * null. Cleared when a boundary cancellation is taken back.
         */
        public ?Carbon $canceledAt = null,
    ) {}

    /**
     * The end of the window this subscription has actually served.
     *
     * The period's end, unless it ended sooner — a cancellation mid-period
     * closes the served window where the customer stopped, and that window is
     * what they owe for.
     */
    public function servedThrough(): Carbon
    {
        if ($this->endedAt !== null && $this->endedAt->lessThan($this->currentPeriodEnd)) {
            return $this->endedAt;
        }

        return $this->currentPeriodEnd;
    }

    /**
     * Whether a phase beginning at this moment lands in an invoiced period.
     *
     * Not `state->isBillable()`, and not the subscription's current period
     * either. Both lag: the trial's end is flipped by a sweep that runs
     * hourly, and it is the same sweep that moves the period onto the first
     * paid one. A change made in that window used to write a phase marked
     * "never invoiced", and the credit for it was lost for good — a whole
     * period's plan difference, per subscription, with nothing in the data
     * saying it had happened.
     *
     * The moment is what decides, because the moment is what the trial's end
     * can be compared against without waiting for anything to be swept.
     *
     * Which states have a document is an allow-list on the enum itself, with
     * a reason on every arm — said as "not terminal" the rule silently let
     * `unpaid` and `paused` through, and neither had been decided.
     */
    public function proratesAt(Carbon $moment): bool
    {
        if (! $this->state->hasDocumentForPeriod()) {
            return false;
        }

        // And the trial's own days, which the state column can still be an
        // hour behind on: a phase beginning before the trial ends is in the
        // period nobody is invoiced for, whatever the state says yet.
        return $this->trialEnd === null || ! $moment->lessThan($this->trialEnd);
    }
}
