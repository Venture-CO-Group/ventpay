<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use InvalidArgumentException;

/**
 * No price can be named for the plan version in the currency.
 *
 * An InvalidArgumentException, as the catalogue's "no such price" always was:
 * the callers that existed before the resolver catch exactly that.
 */
final class PriceNotAvailable extends InvalidArgumentException
{
    public static function for(string $planVersionId, string $currency, string $interval): self
    {
        return new self("Plan version {$planVersionId} has no {$currency} price for one {$interval}.");
    }
}
