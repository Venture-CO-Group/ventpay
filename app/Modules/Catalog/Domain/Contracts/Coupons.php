<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Contracts;

use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Coupons\CouponTerms;
use App\Modules\Catalog\Domain\Coupons\GrantedDiscount;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use DateTimeInterface;

/**
 * Coupons, and granting discounts from them.
 *
 * Redeeming is the only way a discount comes into being, and it freezes the
 * coupon's terms into the grant (specifikáció 8.4).
 */
interface Coupons
{
    public function create(
        string $code,
        CouponDuration $duration,
        ?Percentage $percentage = null,
        ?Money $amount = null,
        ?int $durationInPeriods = null,
        ?DateTimeInterface $redeemBy = null,
        ?int $maxRedemptions = null,
        bool $stackable = false,
        ?string $planId = null,
    ): string;

    public function deactivate(string $code): void;

    public function redeem(
        string $code,
        string $subscriptionId,
        ?string $planId = null,
        ?string $currency = null,
    ): GrantedDiscount;

    /**
     * The terms this coupon would be granted on for a subscription of this
     * plan and currency NOW — or null when `redeem()` would refuse it: not
     * this tenant's, deactivated, past its redeem-by date, out of
     * redemptions, for another plan, or in another currency. A read for
     * whoever must decide whether to offer it (the save offer, ADR 0009); it
     * reserves nothing, so `redeem()` may still refuse a race.
     */
    public function redeemableFor(string $couponId, string $planId, string $currency): ?CouponTerms;

    /** The code of this tenant's coupon, or null for an id it does not have. */
    public function codeOf(string $couponId): ?string;

    /**
     * The terms a subscription's live discounts were granted on.
     *
     * @return list<CouponTerms>
     */
    public function termsFor(string $subscriptionId): array;

    /**
     * The live grants themselves, which know how much longer they last.
     *
     * @return list<GrantedDiscount>
     */
    public function grantsFor(string $subscriptionId): array;

    /**
     * Records that a billing period has closed.
     *
     * A `once` coupon stops here, a `repeating` one counts down, a `forever`
     * one is untouched. Without this every discount would apply for ever —
     * the duration would be a field nobody reads.
     *
     * The period is a parameter, and calling it twice for the same one does
     * nothing the second time. A billing run is restartable by design, and a
     * discount counted down twice takes a period the customer paid for.
     */
    public function consumePeriod(string $subscriptionId, DateTimeInterface $periodStart): void;
}
