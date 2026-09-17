<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Query;

/**
 * One line of a journal entry.
 *
 * The HUF amount travels with the line rather than being recomputed by the
 * reader: it was fixed at the rate of the day the entry was posted, and a
 * report that converts again at today's rate would show a past month moving.
 */
final readonly class JournalLineRow
{
    public function __construct(
        public string $accountCode,
        public int $debitMinor,
        public int $creditMinor,
        public string $currency,
        public int $hufAmountMinor,
    ) {}
}
