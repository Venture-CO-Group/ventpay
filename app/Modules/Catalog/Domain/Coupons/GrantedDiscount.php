<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Coupons;

/**
 * A discount as it was granted: the stored record, not the coupon.
 */
final readonly class GrantedDiscount
{
    public function __construct(
        public string $id,
        public string $code,
        public string $subscriptionId,
        public CouponTerms $terms,
        /** Null is forever; zero means this is its last period. */
        public ?int $periodsRemaining,
    ) {}
}
