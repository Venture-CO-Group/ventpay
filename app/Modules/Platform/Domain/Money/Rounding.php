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
        // Straight to the arithmetic: the shape check below exists for callers
        // that arrive with strings, and an int cast to a string cannot fail it.
        // This is the allocation loops' hot path.
        return self::divide((string) $value, (string) $multiplier, (string) $divisor);
    }

    /**
     * The same rounding where a factor is already past what an int holds.
     *
     * An exchange rate's scale leaves the 64-bit range long before any amount
     * does: two six-decimal quotations and a two-digit minor unit exponent
     * multiply out to 4e16, eight decimals to 4e20. Assembled as PHP integers
     * those become floats silently, and a float factor is the one thing this
     * kernel exists to prevent — so the factors arrive as bcmath strings and
     * the 64-bit check applies to the *result*, where it belongs.
     */
    public static function halfUpExact(string $value, string $multiplier, string $divisor): int
    {
        foreach (['value' => $value, 'multiplier' => $multiplier, 'divisor' => $divisor] as $name => $number) {
            if (preg_match('/^-?\\d+$/', $number) !== 1) {
                // A decimal point here is precision that was already lost
                // somewhere upstream; scientific notation is a float that has
                // been to a string and back.
                throw new InvalidArgumentException("The {$name} '{$number}' is not an integer.");
            }
        }

        return self::divide($value, $multiplier, $divisor);
    }

    /**
     * The arithmetic itself, with the shapes already known good.
     */
    private static function divide(string $value, string $multiplier, string $divisor): int
    {
        if (bccomp($divisor, '0', 0) === 0) {
            throw new InvalidArgumentException('Cannot divide by zero.');
        }

        $product = bcmul($value, $multiplier, 0);
        $absoluteDivisor = self::withoutSign($divisor);

        $negative = (bccomp($product, '0', 0) < 0) !== (bccomp($divisor, '0', 0) < 0);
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
