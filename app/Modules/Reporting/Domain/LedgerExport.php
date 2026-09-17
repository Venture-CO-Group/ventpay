<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use App\Modules\Ledger\Domain\Query\JournalPage;

/**
 * A page of the journal, with the trial balance of the whole window.
 *
 * The trial balance describes the WINDOW, not the page: it is the same on
 * every page, and it is what tells the reader whether the export they are
 * halfway through is going to balance. Recomputing it per page would be the
 * same number anyway; leaving it off every page but the first would make a
 * reader who started at page three unable to check their own download.
 */
final readonly class LedgerExport
{
    /**
     * @param  array<string, array{debit: int, credit: int}>  $trialBalance
     */
    public function __construct(
        public JournalPage $page,
        public array $trialBalance,
        /**
         * Whether the window holds entries the horizon is still withholding.
         *
         * A null cursor with this true means "that is everything that has
         * settled", not "that is everything" — and a reader cannot otherwise
         * tell the two apart. One stuck transaction is enough to make an
         * export quietly short for as long as it stays stuck.
         */
        public bool $withheld,
        public bool $provisional,
    ) {}

    /**
     * Whether the window's debits and credits agree, in HUF.
     *
     * A false here is not a rendering detail: it means the ledger contains an
     * entry that does not balance, which the posting path is supposed to make
     * impossible. Reported rather than thrown, because an export that refuses
     * to run is exactly what somebody needs when they are investigating one.
     */
    public function balances(): bool
    {
        $debit = 0;
        $credit = 0;

        foreach ($this->trialBalance as $totals) {
            $debit += $totals['debit'];
            $credit += $totals['credit'];
        }

        return $debit === $credit;
    }
}
