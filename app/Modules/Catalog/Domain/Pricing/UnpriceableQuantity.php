<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Pricing;

use RuntimeException;

/**
 * The catalogue cannot put a price on this quantity.
 *
 * Raised rather than guessed. A quantity above the highest tier of a price
 * with no unbounded tier means the catalogue is incomplete, and carrying on
 * with the last tier's rate would invoice a number nobody agreed to.
 */
final class UnpriceableQuantity extends RuntimeException
{
    public static function negative(int $quantity): self
    {
        return new self("A quantity of {$quantity} cannot be priced; quantities start at zero.");
    }

    public static function aboveTopTier(int $quantity, int $topTier): self
    {
        return new self(
            "A quantity of {$quantity} is above the highest tier ({$topTier}) and the price has no "
            .'unbounded tier, so the catalogue cannot price it.'
        );
    }
}
