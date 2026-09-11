<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Coupons;

use App\Modules\Platform\Domain\Money\Money;

final readonly class AppliedDiscounts
{
    /**
     * @param  list<DiscountLine>  $lines
     */
    public function __construct(
        public Money $discount,
        public Money $total,
        public array $lines,
    ) {}
}
