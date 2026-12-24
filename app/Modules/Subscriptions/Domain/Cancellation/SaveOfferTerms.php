<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;

/**
 * The one offer a subscription may be shown now (ADR 0009 4.): a discount
 * from the tenant's configured coupon, as it would be granted. Never the
 * coupon's code — a live code is a redeemable discount, and the customer is
 * offered the discount, not the code.
 */
final readonly class SaveOfferTerms
{
    public function __construct(
        public string $offerId,
        public ?Percentage $percentage,
        public ?Money $amount,
        public CouponDuration $duration,
        public ?int $durationInPeriods,
    ) {}
}
