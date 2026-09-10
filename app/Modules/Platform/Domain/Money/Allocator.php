<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

/**
 * The largest remainder method.
 *
 * Every part gets the floor of its exact share, and the minor units left over
 * go to the parts with the largest fractional remainder — largest first, and
 * on a tie, the earlier position. The parts therefore sum to exactly the
 * original amount, which is the only property that matters: a discount split
 * across three lines must not lose a fillér, and must not invent one.
 */
final class Allocator
{
    /**
     * @param  list<int>  $ratios
     * @return list<int>
     */
    public static function largestRemainder(int $amountMinor, array $ratios): array
    {
        $total = array_sum($ratios);
        $negative = $amountMinor < 0;
        $absolute = abs($amountMinor);

        $shares = [];
        $remainders = [];
        $distributed = 0;

        foreach ($ratios as $index => $ratio) {
            $exact = $absolute * $ratio;
            $share = intdiv($exact, $total);

            $shares[$index] = $share;
            $remainders[$index] = $exact - ($share * $total);
            $distributed += $share;
        }

        $leftover = $absolute - $distributed;

        // Largest remainder first; equal remainders keep their order, so the
        // same input always produces the same split.
        $order = array_keys($remainders);
        usort($order, function (int $a, int $b) use ($remainders): int {
            return [$remainders[$b], $a] <=> [$remainders[$a], $b];
        });

        foreach ($order as $index) {
            if ($leftover <= 0) {
                break;
            }

            $shares[$index]++;
            $leftover--;
        }

        ksort($shares);

        return array_values(array_map(
            fn (int $share): int => $negative ? -$share : $share,
            $shares
        ));
    }
}
