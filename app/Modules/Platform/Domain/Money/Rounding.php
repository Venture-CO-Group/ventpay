<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use InvalidArgumentException;

/**
 * Integer arithmetic with one rounding step, half up.
 *
 * bcmath, not PHP integers: an amount times a rate overflows 64 bits long
 * before the amount itself becomes unrealistic, and an overflowed multiply is
 * silent. Half up means away from zero, so negating an amount changes its sign
 * and not its magnitude — a credit note is the mirror of the invoice.
 */
final class Rounding
{
    /**
     * The only implemented direction: half away from zero, so a credit note is
     * the mirror of the invoice. config('ventpay.money.rounding') is checked
     * against this at boot.
     */
    public const MODE = 'half_up';

    /**
     * (value * multiplier) / divisor, rounded half up.
     */
    public static function halfUp(int $value, int $multiplier, int $divisor): int
    {
        if ($divisor === 0) {
            throw new InvalidArgumentException('Cannot divide by zero.');
        }

        $product = bcmul((string) $value, (string) $multiplier, 0);
        $absoluteDivisor = self::withoutSign((string) $divisor);

        $negative = (bccomp($product, '0', 0) < 0) !== ($divisor < 0);
        $absoluteProduct = self::withoutSign($product);

        $quotient = bcdiv($absoluteProduct, $absoluteDivisor, 0);
        $remainder = bcsub($absoluteProduct, bcmul($quotient, $absoluteDivisor, 0), 0);

        // Half or more rounds up, in absolute terms.
        if (bccomp(bcmul($remainder, '2', 0), $absoluteDivisor, 0) >= 0) {
            $quotient = bcadd($quotient, '1', 0);
        }

        $result = $negative ? '-'.$quotient : $quotient;

        return self::toInt($result);
    }

    /**
     * Exact integer arithmetic that refuses to wrap.
     *
     * PHP turns an integer overflow into a float, quietly, and a float amount
     * of money is the one thing this kernel exists to prevent. Every operation
     * that can leave the 64-bit range goes through here.
     */
    public static function add(int $left, int $right): int
    {
        return self::toInt(bcadd((string) $left, (string) $right, 0));
    }

    public static function subtract(int $left, int $right): int
    {
        return self::toInt(bcsub((string) $left, (string) $right, 0));
    }

    public static function multiply(int $left, int $right): int
    {
        return self::toInt(bcmul((string) $left, (string) $right, 0));
    }

    /**
     * The 64-bit range check, for callers that already work in bcmath strings.
     */
    public static function toIntExact(string $value): int
    {
        return self::toInt($value);
    }

    private static function toInt(string $value): int
    {
        if (bccomp($value, (string) PHP_INT_MAX, 0) > 0 || bccomp($value, (string) PHP_INT_MIN, 0) < 0) {
            throw new AmountOutOfRange($value);
        }

        return (int) $value;
    }

    /**
     * bcmath has no absolute value, and a leading minus is the whole of it.
     */
    private static function withoutSign(string $number): string
    {
        return ltrim($number, '-');
    }
}
