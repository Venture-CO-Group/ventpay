<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Contracts\MrrMovementReport;
use App\Modules\Reporting\Domain\MonthlyRecurringRevenue;
use App\Modules\Reporting\Domain\MrrMovement;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use App\Modules\Subscriptions\Domain\Query\RecurringCharge;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * New and churned run rate over a window. The same rules as the snapshot
 * (`CompositeRevenueReport`): fixed-price items only, converted to forint on
 * the day asked, a currency without a usable quotation named and left out.
 */
final readonly class CompositeMrrMovementReport implements MrrMovementReport
{
    public function __construct(
        private SubscriptionReportQuery $subscriptions,
        private Catalogue $catalogue,
        private Currencies $currencies,
        private Fx $fx,
    ) {}

    public function between(Carbon $from, Carbon $to): MrrMovement
    {
        $unconvertible = [];
        $stale = false;

        $new = $this->valued(iterator_to_array($this->subscriptions->chargesCrossing($from, $to, true), false), $to, $unconvertible, $stale);
        $churn = $this->valued(iterator_to_array($this->subscriptions->chargesCrossing($from, $to, false), false), $to, $unconvertible, $stale);

        return new MrrMovement(
            windowStart: $from->toIso8601String(),
            windowEnd: $to->toIso8601String(),
            new: $new,
            churn: $churn,
            unconvertible: array_values(array_unique($unconvertible)),
            fxStale: $stale,
        );
    }

    /**
     * @param  list<RecurringCharge>  $charges
     * @param  list<string>  $unconvertible
     */
    private function valued(array $charges, Carbon $on, array &$unconvertible, bool &$stale): Money
    {
        $huf = $this->currencies->get('HUF');
        $sum = Money::zero($huf);

        if ($charges === []) {
            return $sum;
        }

        // One catalogue read for the whole list, never one per charge.
        $prices = $this->catalogue->pricesByIds(array_values(array_unique(array_map(
            fn (RecurringCharge $charge): string => $charge->priceId,
            $charges,
        ))));

        $monthly = new MonthlyRecurringRevenue;

        foreach ($charges as $charge) {
            $price = $prices[$charge->priceId] ?? null;

            if ($price === null || $price->amount === null
                || ! in_array($price->definition->model, [PricingModel::Flat, PricingModel::PerUnit], true)) {
                continue;
            }

            try {
                $monthly->add($price->amount->times($charge->quantity), $charge->interval, $charge->intervalCount);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        foreach ($monthly->currencies() as $code) {
            $total = $monthly->total($this->currencies->get($code));

            if ($code === 'HUF') {
                $sum = $sum->plus($total);

                continue;
            }

            try {
                $conversion = $this->fx->convert($total, $huf, $on->toDateString());
            } catch (FxRateTooOld|UnknownFxCurrency) {
                $unconvertible[] = $code;

                continue;
            }

            $stale = $stale || $conversion->stale;
            $sum = $sum->plus($conversion->amount);
        }

        return $sum;
    }
}
