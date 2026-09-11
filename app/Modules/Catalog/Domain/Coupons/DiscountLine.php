<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Coupons;

use App\Modules\Platform\Domain\Money\Money;

/**
 * One coupon's contribution, kept separate.
 *
 * Two coupons that together take 2 800 off are not one 2 800 discount: the
 * document has to show which coupon took what, or a dispute about one of them
 * cannot be answered.
 */
final readonly class DiscountLine
{
    public function __construct(
        public string $code,
        public Money $amount,
    ) {}
}
