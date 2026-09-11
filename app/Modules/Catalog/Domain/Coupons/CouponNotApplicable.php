<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Coupons;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

/**
 * This coupon cannot be used here.
 *
 * The reasons are deliberately separate messages: a customer service reply of
 * "invalid coupon" to someone holding a euro coupon on a forint subscription
 * costs more time than the sentence saved.
 */
final class CouponNotApplicable extends RuntimeException implements Unprocessable
{
    public function problemType(): string
    {
        return 'coupon-not-applicable';
    }

    /**
     * The message is about the caller's own coupon and amount, so it can go
     * back to them as-is — no other tenant's data appears in any of them.
     */
    public function problemDetail(): string
    {
        return $this->getMessage();
    }

    public static function wrongCurrency(string $code, string $couponCurrency, string $subtotalCurrency): self
    {
        return new self(
            "Coupon {$code} is in {$couponCurrency} and cannot discount a {$subtotalCurrency} amount."
        );
    }

    public static function notStackable(string $code): self
    {
        return new self("Coupon {$code} cannot be combined with another coupon.");
    }

    public static function unknown(string $code): self
    {
        // Deliberately the same answer for "no such code", "another tenant's
        // code" and "withdrawn": none of them should confirm that a code
        // exists somewhere.
        return new self("Coupon {$code} cannot be redeemed.");
    }

    public static function expired(string $code): self
    {
        return new self("Coupon {$code} is past its redemption date.");
    }

    public static function exhausted(string $code): self
    {
        return new self("Coupon {$code} has reached its redemption limit.");
    }

    public static function wrongPlan(string $code): self
    {
        return new self("Coupon {$code} does not apply to this plan.");
    }

    public static function alreadyRedeemed(string $code): self
    {
        return new self("Coupon {$code} is already applied to this subscription.");
    }
}
