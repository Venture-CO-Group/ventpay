<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\Query\CurrencyAccountPosition;
use Illuminate\Support\Carbon;

/**
 * What a per-currency statement may ask the ledger (M7.11). Read-only, like
 * `Journal`, and under the same settled horizon.
 */
interface CurrencyPositions
{
    /**
     * Every account that has a balance before `$from` or a movement in
     * `[$from, $to)`, per currency of the booked lines, ordered by currency
     * then account. Amounts are the lines' own currency, in minor units.
     *
     * One horizon for the whole answer (pass the same `$settledBelow` the
     * caller read `Journal::settledBelow()` for): the opening, the movements
     * and therefore the closing of two adjacent windows describe one set of
     * entries, which is what makes one period's closing the next one's opening.
     *
     * @return list<CurrencyAccountPosition>
     */
    public function positions(Carbon $from, Carbon $to, ?int $settledBelow = null): array;
}
