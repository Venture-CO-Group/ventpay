<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

final readonly class CouponPage
{
    /**
     * @param  list<CouponView>  $coupons
     */
    public function __construct(
        public array $coupons,
        public ?string $nextCursor = null,
    ) {}
}
