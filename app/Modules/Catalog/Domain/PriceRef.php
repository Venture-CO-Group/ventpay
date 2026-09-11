<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A stored price, with the definition the calculator runs on.
 */
final readonly class PriceRef
{
    public function __construct(
        public string $id,
        public string $planVersionId,
        public string $currency,
        public string $interval,
        public int $intervalCount,
        public PriceDefinition $definition,
        /** Null for tiered prices, where the amounts live on the tiers. */
        public ?Money $amount = null,
    ) {}
}
