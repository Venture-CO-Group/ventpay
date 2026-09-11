<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Pricing;

use App\Modules\Platform\Domain\Money\Money;

/**
 * Turns a price and a quantity into an amount.
 *
 * The only place any of the six models is implemented. A second copy — a
 * "preview" calculator, a reporting estimate — is how a quote and an invoice
 * start disagreeing, and the customer is always shown the cheaper one first.
 *
 * Money throughout: integer minor units, no float, no intermediate rounding.
 */
final class PriceCalculator
{
    public function total(PriceDefinition $price, int $quantity): Money
    {
        if ($quantity < 0) {
            throw UnpriceableQuantity::negative($quantity);
        }

        return match ($price->model) {
            PricingModel::Flat => $this->amount($price),
            PricingModel::PerUnit, PricingModel::Metered => $this->amount($price)->times($quantity),
            PricingModel::Package => $this->packages($price, $quantity),
            PricingModel::TieredGraduated => $this->graduated($price, $quantity),
            PricingModel::TieredVolume => $this->volume($price, $quantity),
        };
    }

    /**
     * A started package is a whole package: half of one cannot be delivered,
     * and rounding the count down would hand out the remainder for free.
     */
    private function packages(PriceDefinition $price, int $quantity): Money
    {
        $size = (int) $price->packageSize;

        // intdiv on the raw sum would overflow into a float near PHP_INT_MAX
        // and then raise a TypeError; this form cannot overflow at all.
        $packages = intdiv($quantity, $size) + ($quantity % $size === 0 ? 0 : 1);

        return $this->amount($price)->times($packages);
    }

    /**
     * Graduated: each tier prices only the units that fall inside it.
     */
    private function graduated(PriceDefinition $price, int $quantity): Money
    {
        $total = Money::zero($price->currency);
        $remaining = $quantity;
        $previous = 0;

        foreach ($price->tiers as $tier) {
            if ($remaining <= 0) {
                break;
            }

            $capacity = $tier->isUnbounded() ? $remaining : $tier->upTo - $previous;
            $inTier = min($remaining, $capacity);

            $total = $total
                ->plus(Money::of($tier->flatAmountMinor, $price->currency))
                ->plus(Money::of($tier->unitAmountMinor, $price->currency)->times($inTier));

            $remaining -= $inTier;
            $previous = $tier->upTo ?? $previous;
        }

        if ($remaining > 0) {
            throw UnpriceableQuantity::aboveTopTier($quantity, $previous);
        }

        return $total;
    }

    /**
     * Volume: the whole quantity is priced at the rate of the tier it reaches.
     *
     * Nothing used, nothing charged — including the tier's flat fee. The
     * graduated model reaches that conclusion by having no units to price, and
     * the two must not answer differently for the same zero usage: that is one
     * invoice or another for a customer who did nothing.
     */
    private function volume(PriceDefinition $price, int $quantity): Money
    {
        if ($quantity === 0) {
            return Money::zero($price->currency);
        }

        foreach ($price->tiers as $tier) {
            if ($tier->isUnbounded() || $quantity <= $tier->upTo) {
                return Money::of($tier->flatAmountMinor, $price->currency)
                    ->plus(Money::of($tier->unitAmountMinor, $price->currency)->times($quantity));
            }
        }

        $top = 0;

        foreach ($price->tiers as $tier) {
            $top = max($top, $tier->upTo ?? $top);
        }

        throw UnpriceableQuantity::aboveTopTier($quantity, $top);
    }

    private function amount(PriceDefinition $price): Money
    {
        return $price->amount ?? Money::zero($price->currency);
    }
}
