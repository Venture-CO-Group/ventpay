<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\ProrationCalculator;
use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\SubscriptionPhaseRef;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Proration read off the subscription's phases.
 *
 * The phases record which plan version was in force for which stretch, so they
 * are what the billing run reads when it makes the document — and reading the
 * same rows for the preview is what keeps the two answers identical. Nothing
 * is stored: both paths derive the figures from the same source with the same
 * calculator.
 *
 * Everything it needs arrives through contracts. Querying subscription_phases
 * here would be the module boundary crossing that the subscription service's
 * own comments warn about, and it would hide the fact that a phase carries a
 * quantity.
 */
final class PhaseProrationPlanner implements ProrationPlanner
{
    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly Catalogue $catalogue,
        private readonly Currencies $currencies,
        private readonly Tenants $tenants,
        private readonly ProrationCalculator $calculator,
    ) {}

    public function preview(string $subscriptionId, string $planVersionId, ?int $quantity = null): ProrationResult
    {
        $subscription = $this->subscriptions->find($subscriptionId);

        if (! $this->catalogue->version($planVersionId)->isPublished()) {
            // Showing a price for a draft would be showing a change that
            // /change then refuses.
            throw new InvalidArgumentException(
                "Plan version {$planVersionId} is not published, so nothing can move onto it."
            );
        }

        $phases = $this->phases($subscription);
        $last = $phases === [] ? null : $phases[count($phases) - 1];

        $hypothetical = new SubscriptionPhaseRef(
            planVersionId: $planVersionId,
            // The seats the subscription already has, unless the caller is
            // asking about a different number.
            quantity: $quantity ?? ($last === null ? 1 : $last->quantity),
            startedAt: Date::now(),
        );

        return $this->prorateAcross($subscription, [...$phases, $hypothetical]);
    }

    public function forRecordedChange(string $subscriptionId): ProrationResult
    {
        $subscription = $this->subscriptions->find($subscriptionId);

        return $this->prorateAcross($subscription, $this->phases($subscription));
    }

    /**
     * @return list<SubscriptionPhaseRef>
     */
    private function phases(SubscriptionRef $subscription): array
    {
        return $this->subscriptions->phasesIn(
            $subscription->id,
            $subscription->currentPeriodStart,
            $subscription->currentPeriodEnd,
        );
    }

    /**
     * Every boundary inside the period, not just the last one.
     *
     * A customer who moves Pro → Business → Enterprise in one month owes three
     * figures, not one: taking only the final pair hands them the middle
     * plan's difference for free, or charges it twice, depending which way
     * they moved.
     *
     * @param  list<SubscriptionPhaseRef>  $phases
     */
    private function prorateAcross(SubscriptionRef $subscription, array $phases): ProrationResult
    {
        $currency = $this->currencies->get($subscription->currency);

        if (! $subscription->state->isBillable()) {
            // Nothing was invoiced for this period, so there is nothing to
            // credit. A trial that upgrades mid-period would otherwise produce
            // a credit for money nobody ever charged — a straight loss on the
            // next invoice. past_due is billable's other side: the document
            // exists, it is simply unpaid, and that does get prorated.
            return new ProrationResult([], $currency);
        }

        $period = new Period($subscription->currentPeriodStart, $subscription->currentPeriodEnd);
        $timezone = $this->tenants->timezone();
        $lines = [];

        for ($i = 1; $i < count($phases); $i++) {
            $previous = $phases[$i - 1];
            $current = $phases[$i];

            if ($current->startedAt->lessThanOrEqualTo($period->start)) {
                // A boundary at or before the period's start belongs to an
                // earlier period, which has been billed already.
                continue;
            }

            $result = $this->calculator->planChange(
                period: $period,
                changeAt: $current->startedAt,
                oldAmount: $this->amountOf($previous, $subscription),
                newAmount: $this->amountOf($current, $subscription),
                timezone: $timezone,
                oldPlanVersionId: $previous->planVersionId,
                newPlanVersionId: $current->planVersionId,
                oldQuantity: $previous->quantity,
                newQuantity: $current->quantity,
            );

            $lines = [...$lines, ...$result->lines];
        }

        return new ProrationResult($lines, $currency);
    }

    /**
     * What a phase costs for a whole period: the unit price times the seats.
     *
     * Multiplied before the split, not after: ten seats prorated as one and
     * then multiplied would round once instead of once per whole, and the
     * customer would be a few forint out in one direction every time.
     */
    private function amountOf(SubscriptionPhaseRef $phase, SubscriptionRef $subscription): Money
    {
        $price = $this->catalogue->priceFor(
            $phase->planVersionId,
            $subscription->currency,
            $subscription->billingInterval,
            $subscription->intervalCount,
        );

        if ($price->amount === null) {
            // A tiered or metered price has no single periodic amount, so
            // there is nothing to split by day. Usage is prorated by usage,
            // and that arrives with metering.
            throw new InvalidArgumentException(
                "Plan version {$phase->planVersionId} is priced by usage, which cannot be prorated by day."
            );
        }

        return $price->amount->times($phase->quantity);
    }
}
