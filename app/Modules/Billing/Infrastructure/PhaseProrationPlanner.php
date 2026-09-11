<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\ProrationCalculator;
use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Proration read off the subscription's phases.
 *
 * The phases are the record of which plan version was in force for which
 * stretch, so they are what the billing run will read when it makes the
 * document — and reading the same rows for the preview is what keeps the two
 * answers identical. Nothing here is stored: the figures are derived on both
 * paths from the same source by the same calculator.
 */
final class PhaseProrationPlanner implements ProrationPlanner
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Subscriptions $subscriptions,
        private readonly Catalogue $catalogue,
        private readonly Currencies $currencies,
        private readonly ProrationCalculator $calculator,
    ) {}

    public function preview(string $subscriptionId, string $planVersionId): ProrationResult
    {
        $subscription = $this->subscriptions->find($subscriptionId);

        return $this->prorate(
            $subscription,
            $subscription->planVersionId,
            $planVersionId,
            Date::now(),
        );
    }

    public function forRecordedChange(string $subscriptionId): ProrationResult
    {
        $subscription = $this->subscriptions->find($subscriptionId);

        // The two phases that meet inside the current period: the one that
        // ended and the one that started. Anything earlier belongs to a period
        // that has already been billed.
        $phases = $this->table('subscription_phases')
            ->where('subscription_id', $subscriptionId)
            ->where('started_at', '>=', $subscription->currentPeriodStart)
            ->orderBy('started_at')
            ->get();

        if ($phases->count() < 2) {
            return new ProrationResult([], $this->currencies->get($subscription->currency));
        }

        $previous = $phases[$phases->count() - 2];
        $current = $phases[$phases->count() - 1];

        return $this->prorate(
            $subscription,
            (string) $previous->plan_version_id,
            (string) $current->plan_version_id,
            Carbon::parse((string) $current->started_at),
        );
    }

    private function prorate(
        SubscriptionRef $subscription,
        string $fromVersionId,
        string $toVersionId,
        Carbon $changeAt,
    ): ProrationResult {
        if ($fromVersionId === $toVersionId) {
            return new ProrationResult([], $this->currencies->get($subscription->currency));
        }

        $interval = $this->intervalOf($subscription->id);

        $old = $this->amountOf($fromVersionId, $subscription->currency, $interval);
        $new = $this->amountOf($toVersionId, $subscription->currency, $interval);

        return $this->calculator->planChange(
            period: new Period($subscription->currentPeriodStart, $subscription->currentPeriodEnd),
            changeAt: $changeAt,
            oldAmount: $old,
            newAmount: $new,
            timezone: $this->timezone(),
            oldPlanVersionId: $fromVersionId,
            newPlanVersionId: $toVersionId,
        );
    }

    private function amountOf(string $planVersionId, string $currency, object $interval): Money
    {
        $price = $this->catalogue->priceFor(
            $planVersionId,
            $currency,
            $interval->billing_interval,
            $interval->interval_count,
        );

        if ($price->amount === null) {
            // A tiered or metered price has no single periodic amount, so
            // there is nothing to split by days. Usage is prorated by usage,
            // and that arrives with metering.
            throw new InvalidArgumentException(
                "Plan version {$planVersionId} is priced by usage, which cannot be prorated by day."
            );
        }

        return $price->amount;
    }

    private function intervalOf(string $subscriptionId): object
    {
        /** @var object{billing_interval: string, interval_count: int} $row */
        $row = $this->table('subscriptions')
            ->where('id', $subscriptionId)
            ->first(['billing_interval', 'interval_count']);

        return $row;
    }

    private function timezone(): string
    {
        return (string) $this->database->connection()
            ->table('tenants')
            ->where('id', $this->tenants->id())
            ->value('timezone');
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
