<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Query;

/**
 * One account's position in ONE currency over a window (M7.11), in that
 * currency's own minor units — the journal's `debit_minor` / `credit_minor`
 * as booked, never the forint column and never converted.
 *
 * `openingMinor` is debit less credit of everything booked BEFORE the window;
 * the movements are the window's own. The closing balance is not stored here:
 * it is opening + debit − credit, said once by the statement.
 */
final readonly class CurrencyAccountPosition
{
    public function __construct(
        public string $currency,
        public string $account,
        public int $openingMinor,
        public int $debitMinor,
        public int $creditMinor,
    ) {}
}
