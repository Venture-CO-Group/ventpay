<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use Illuminate\Support\Carbon;

/**
 * A coupon as the screen shows it. Exactly one of percentage and amount is
 * set — the schema's `coupons_percent_or_amount` check says so.
 */
final readonly class CouponView
{
    public function __construct(
        public string $id,
        public string $code,
        public ?Percentage $percentage,
        public ?Money $amount,
        public CouponDuration $duration,
        public ?int $durationInPeriods,
        public ?Carbon $redeemBy,
        public int $timesRedeemed,
        public ?int $maxRedemptions,
        public bool $stackable,
        public bool $active,
        /** Null: every plan. */
        public ?string $planKey,
        /** A plan key is unique per product, not per tenant: `pro` can be two plans. */
        public ?string $productKey = null,
    ) {}
}
