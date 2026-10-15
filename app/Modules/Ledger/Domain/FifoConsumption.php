<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use App\Modules\Platform\Domain\Money\Allocator;
use InvalidArgumentException;

/**
 * What a decrease of a foreign-currency position takes from its lots, oldest
 * first, and the forints those lots carried (ADR 0011, FIFO by owner decision
 * 2026-10-15).
 *
 * A lot taken whole gives all its forints; a lot taken in part gives its share
 * by largest remainder over [taken, left] — one rounding, and what is taken
 * and what stays add up to the lot's forints to the unit. A decrease larger
 * than the lots is not invented a carrying value for: the excess is reported
 * as unmatched, and the caller books no difference on it.
 */
final class FifoConsumption
{
    /**
     * @param  list<array{id: string, amount: int, huf: int}>  $lots  oldest first
     * @return array{takes: list<array{id: string, amount: int, huf: int}>, carrying: int, unmatched: int}
     */
    public static function consume(array $lots, int $amount): array
    {
        if ($amount < 0) {
            throw new InvalidArgumentException('A decrease cannot be negative.');
        }

        $left = $amount;
        $takes = [];
        $carrying = 0;

        foreach ($lots as $lot) {
            if ($left === 0) {
                break;
            }

            if ($lot['amount'] <= 0) {
                continue;
            }

            $take = min($lot['amount'], $left);
            $huf = $take === $lot['amount']
                ? $lot['huf']
                : Allocator::largestRemainder($lot['huf'], [$take, $lot['amount'] - $take])[0];

            $takes[] = ['id' => $lot['id'], 'amount' => $take, 'huf' => $huf];
            $carrying += $huf;
            $left -= $take;
        }

        return ['takes' => $takes, 'carrying' => $carrying, 'unmatched' => $left];
    }
}
