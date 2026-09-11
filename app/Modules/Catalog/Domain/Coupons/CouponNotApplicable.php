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
    /** Not $code: Exception already owns that property, and it is an int there. */
    private string $couponCode = '';

    private static function withCode(string $code, string $message): self
    {
        $exception = new self($message);
        $exception->couponCode = $code;

        return $exception;
    }

    public function problemType(): string
    {
        return 'coupon-not-applicable';
    }

    /**
     * Only what the caller sent us: the code they tried.
     *
     * The reason — unknown, expired, exhausted, wrong plan — stays in the log
     * and never reaches the response. The API answer is the same for all of
     * them on purpose, so it cannot be used to find out which codes exist.
     */
    public function problemParameters(): array
    {
        return ['code' => $this->couponCode];
    }

    public static function wrongCurrency(string $code, string $couponCurrency, string $subtotalCurrency): self
    {
        return self::withCode($code, "Coupon {$code} is in {$couponCurrency} and cannot discount a {$subtotalCurrency} amount.");
    }

    public static function notStackable(string $code): self
    {
        return self::withCode($code, "Coupon {$code} cannot be combined with another coupon.");
    }

    public static function unknown(string $code): self
    {
        // Deliberately the same answer for "no such code", "another tenant's
        // code" and "withdrawn": none of them should confirm that a code
        // exists somewhere.
        return self::withCode($code, "Coupon {$code} cannot be redeemed.");
    }

    public static function expired(string $code): self
    {
        return self::withCode($code, "Coupon {$code} is past its redemption date.");
    }

    public static function exhausted(string $code): self
    {
        return self::withCode($code, "Coupon {$code} has reached its redemption limit.");
    }

    public static function wrongPlan(string $code): self
    {
        return self::withCode($code, "Coupon {$code} does not apply to this plan.");
    }

    public static function alreadyRedeemed(string $code): self
    {
        return self::withCode($code, "Coupon {$code} is already applied to this subscription.");
    }
}
