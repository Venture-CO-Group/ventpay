<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Rounding;
use InvalidArgumentException;

/**
 * A document's tax, shared out across its lines.
 *
 * The tax is rounded ONCE, on the document's net (CLAUDE.md 5: one rounding in
 * an amount's life) — the fiscal document states one net and one VAT figure,
 * and a sum of per-line roundings could differ from it by a unit per line.
 * The lines' figures are a split of that one number, not a second rounding.
 *
 * The largest remainder method, with FLOOR division rather than truncation:
 * a proration credit is a negative line, which the platform `Allocator`
 * refuses, and flooring is what keeps "the parts never overshoot, and the
 * leftover is handed out one unit at a time" true for a signed share. Every
 * line ends up the floor of its exact share or one more, and the parts sum to
 * the whole bit for bit. On all-positive lines it is the same split the
 * `Allocator` makes.
 */
final class LineTax
{
    /**
     * @param  list<int>  $amounts  the lines' net amounts, in order
     * @return list<int>
     */
    public static function split(int $documentTax, array $amounts): array
    {
        if ($amounts === []) {
            throw new InvalidArgumentException('A document without lines has no tax to split.');
        }

        $subtotal = '0';

        foreach ($amounts as $amount) {
            $subtotal = bcadd($subtotal, (string) $amount, 0);
        }

        if (bccomp($subtotal, '0', 0) === 0) {
            if ($documentTax !== 0) {
                throw new InvalidArgumentException('A document whose lines net to zero cannot carry tax.');
            }

            return array_fill(0, count($amounts), 0);
        }

        // A positive denominator, so the remainder below is in [0, subtotal).
        $sign = bccomp($subtotal, '0', 0) < 0 ? '-1' : '1';
        $denominator = bcmul($subtotal, $sign, 0);

        $shares = [];
        $remainders = [];
        $distributed = '0';

        foreach ($amounts as $index => $amount) {
            $numerator = bcmul(bcmul((string) $documentTax, (string) $amount, 0), $sign, 0);

            $share = bcdiv($numerator, $denominator, 0);
            $remainder = bcmod($numerator, $denominator, 0);

            // bcdiv truncates towards zero; the method needs the floor.
            if (bccomp($remainder, '0', 0) < 0) {
                $share = bcsub($share, '1', 0);
                $remainder = bcadd($remainder, $denominator, 0);
            }

            $shares[$index] = $share;
            $remainders[$index] = $remainder;
            $distributed = bcadd($distributed, $share, 0);
        }

        $leftover = bcsub((string) $documentTax, $distributed, 0);

        // Largest remainder first; a tie keeps the earlier line, so the same
        // document always splits the same way.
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

        return array_values(array_map(fn (string $share): int => Rounding::toIntExact($share), $shares));
    }
}
