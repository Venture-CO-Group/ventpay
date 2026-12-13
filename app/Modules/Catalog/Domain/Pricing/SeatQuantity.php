<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Pricing;

/**
 * The quantity rule of a price (v1.33.0): what a subscription's seat count may
 * be, asked of the price and nowhere else.
 *
 * - flat and metered carry no seats: the fee is one fee, and the usage is
 *   measured, not chosen — the only quantity is one;
 * - per_unit and package take any positive count;
 * - tiered takes the counts its tiers can price (the same question the
 *   billing run's `PriceCalculator` would ask, so a refused quantity here is
 *   exactly a quantity that would fail there).
 */
final class SeatQuantity
{
    /**
     * @throws QuantityRefused
     */
    public static function assertAllowed(PriceDefinition $price, int $quantity): void
    {
        if ($quantity < 1) {
            throw QuantityRefused::belowOne($price->model, $quantity);
        }

        switch ($price->model) {
            case PricingModel::Flat:
            case PricingModel::Metered:
                if ($quantity !== 1) {
                    throw QuantityRefused::notApplicable($price->model, $quantity);
                }

                return;

            case PricingModel::PerUnit:
            case PricingModel::Package:
                return;

            case PricingModel::TieredGraduated:
            case PricingModel::TieredVolume:
                try {
                    (new PriceCalculator)->total($price, $quantity);
                } catch (UnpriceableQuantity) {
                    throw QuantityRefused::aboveTiers($price->model, $quantity);
                }

                return;
        }
    }
}
