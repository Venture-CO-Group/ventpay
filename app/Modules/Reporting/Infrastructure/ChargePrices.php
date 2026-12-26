<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\PriceNotAvailable;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Query\RecurringCharge;
use InvalidArgumentException;

/**
 * What a recurring charge is actually sold at (HUMAN-QUEUE #178 (g), (e8)).
 *
 * The item of a subscription points at a LIST price. The phase it runs on may
 * have been sold at something else: an MNB-derived amount in another currency
 * than the item's price (the item then points at the base-currency row), or a
 * country override. A run rate read off the list price counts forints that
 * were never charged, in the wrong currency, so every report that values a
 * charge asks here instead of reading the catalogue itself.
 *
 * Order, the resolver's own: the pinned amount (nothing is asked again), the
 * country override, the list price. The override goes through the catalogue's
 * ONE price resolver and is remembered per (version, currency, interval,
 * country), so the number of queries follows the number of distinct prices,
 * not the number of subscriptions.
 */
final class ChargePrices
{
    /** @var array<string, Money|null> */
    private array $overridden = [];

    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly PriceResolver $resolver,
        private readonly Currencies $currencies,
    ) {}

    /**
     * Index for index with the charges; null where the charge has no price row at all.
     *
     * @param  list<RecurringCharge>  $charges
     * @return list<ChargePrice|null>
     */
    public function forCharges(array $charges): array
    {
        if ($charges === []) {
            return [];
        }

        // One catalogue read for the whole list, never one per charge.
        $listed = $this->catalogue->pricesByIds(array_values(array_unique(array_map(
            fn (RecurringCharge $charge): string => $charge->priceId,
            $charges,
        ))));

        $priced = [];

        foreach ($charges as $charge) {
            $list = $listed[$charge->priceId] ?? null;

            if ($list === null) {
                $priced[] = null;

                continue;
            }

            $model = $list->definition->model;
            $amount = $list->amount;

            if ($charge->fxPin !== null) {
                // Sold at this amount, in this currency. The model is the base
                // price's: a derivation exists only for fixed-amount models.
                $amount = Money::of($charge->fxPin->amountMinor, $this->currencies->get($charge->fxPin->currency));
            } elseif ($charge->priceCountry !== null && $charge->planVersionId !== null && $model->isOverridable() && $amount !== null) {
                $amount = $this->overrideFor($charge) ?? $amount;
            }

            $priced[] = new ChargePrice($model, $amount);
        }

        return $priced;
    }

    private function overrideFor(RecurringCharge $charge): ?Money
    {
        $key = implode('|', [$charge->planVersionId, $charge->currency, $charge->interval, $charge->intervalCount, $charge->priceCountry]);

        if (! array_key_exists($key, $this->overridden)) {
            try {
                $resolved = $this->resolver->resolve(
                    (string) $charge->planVersionId,
                    $charge->currency,
                    $charge->interval,
                    $charge->intervalCount,
                    $charge->priceCountry,
                )->price;

                $this->overridden[$key] = $resolved->amount;
            } catch (PriceNotAvailable|InvalidArgumentException) {
                // Nothing to override: the list price stands, which is what
                // the report said before the country existed.
                $this->overridden[$key] = null;
            }
        }

        return $this->overridden[$key];
    }

    public function isFixed(PricingModel $model): bool
    {
        return $model === PricingModel::Flat || $model === PricingModel::PerUnit;
    }
}
