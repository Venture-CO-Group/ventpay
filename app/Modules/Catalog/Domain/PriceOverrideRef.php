<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Platform\Domain\Money\Money;

/**
 * One country's amount for one price.
 */
final readonly class PriceOverrideRef
{
    public function __construct(
        public string $id,
        public string $priceId,
        public string $country,
        public Money $amount,
    ) {}
}
