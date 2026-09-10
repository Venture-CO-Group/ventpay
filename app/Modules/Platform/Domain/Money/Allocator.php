<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use InvalidArgumentException;

/**
 * The largest remainder method.
 *
 * Every part gets the floor of its exact share, and the minor units left over
 * go to the parts with the largest fractional remainder — largest first, and
 * on a tie, the earlier position. The parts therefore sum to exactly the
 * original amount, which is the only property that matters: a discount split
 * across three lines must not lose a fillér, and must not invent one.
 *
 * The arithmetic runs through bcmath, not PHP integers. Amount times ratio
 * leaves the 64-bit range at realistic values — allocating 100 000 EUR by a
 * byte count of one terabyte is enough — and PHP answers an overflow with a
 * float, which is the first of the fourteen prohibitions.
 */
final class Allocator
{
    /**
     * @param  array<mixed>  $ratios  declared loosely on purpose: from a caller
     *                                without strict_types, PHP coerces silently,
     *                                so the element types are checked here
     * @return list<int>
     */
    public static function largestRemainder(int $amountMinor, array $ratios): array
    {
        self::assertUsableRatios($ratios);

        $total = '0';

        foreach ($ratios as $ratio) {
            $total = bcadd($total, (string) $ratio, 0);
        }

        if (bccomp($total, '0', 0) === 0) {
            throw new InvalidArgumentException('Allocation ratios cannot all be zero.');
        }

        $negative = $amountMinor < 0;
        // Not abs(): abs(PHP_INT_MIN) is a float, and this is the one place
        // that must not turn an amount into one.
        $absolute = ltrim((string) $amountMinor, '-');

        $shares = [];
        $remainders = [];
        $distributed = '0';

        foreach ($ratios as $index => $ratio) {
            $exact = bcmul($absolute, (string) $ratio, 0);
            $share = bcdiv($exact, $total, 0);

            $shares[$index] = $share;
            $remainders[$index] = bcsub($exact, bcmul($share, $total, 0), 0);
            $distributed = bcadd($distributed, $share, 0);
        }

        $leftover = bcsub($absolute, $distributed, 0);

        // Largest remainder first; equal remainders keep their order, so the
        // same input always produces the same split.
        $order = array_keys($remainders);
        usort($order, function (int $a, int $b) use ($remainders): int {
            $comparison = bccomp($remainders[$b], $remainders[$a], 0);

            return $comparison !== 0 ? $comparison : $a <=> $b;
        });

        foreach ($order as $index) {
            if (bccomp($leftover, '0', 0) <= 0) {
                break;
            }

            $shares[$index] = bcadd($shares[$index], '1', 0);
            $leftover = bcsub($leftover, '1', 0);
        }

        ksort($shares);

        return array_values(array_map(
            fn (string $share): int => Rounding::toIntExact($negative ? '-'.$share : $share),
            $shares
        ));
    }

    /**
     * The invariants belong here, not only in Money::allocate: this is a public
     * domain class, and "the parts sum to the whole" must not depend on who
     * called it. An empty ratio list used to return an empty array, losing the
     * amount silently.
     *
     * @param  array<mixed>  $ratios
     */
    private static function assertUsableRatios(array $ratios): void
    {
        if ($ratios === []) {
            throw new InvalidArgumentException('Allocation needs at least one ratio.');
        }

        foreach ($ratios as $ratio) {
            if (! is_int($ratio)) {
                throw new InvalidArgumentException(
                    'An allocation ratio must be an integer, got '.get_debug_type($ratio).'.'
                );
            }

            if ($ratio < 0) {
                throw new InvalidArgumentException('A ratio cannot be negative.');
            }
        }
    }
}
