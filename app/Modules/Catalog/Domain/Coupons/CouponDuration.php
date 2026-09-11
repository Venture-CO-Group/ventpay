<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Coupons;

/**
 * How long a coupon keeps discounting (specifikáció 8.4).
 */
enum CouponDuration: string
{
    case Once = 'once';
    case Repeating = 'repeating';
    case Forever = 'forever';
}
