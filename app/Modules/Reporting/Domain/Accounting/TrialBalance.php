<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use App\Modules\Platform\Domain\Money\Money;

/**
 * The ledger's own movement per account over the period, in forint (the
 * `huf_amount_minor` column fixed at posting) — nothing recomputed.
 */
final readonly class TrialBalance
{
    /**
     * @param  list<TrialBalanceRow>  $rows  by account code
     */
    public function __construct(
        public array $rows,
        public Money $totalDebit,
        public Money $totalCredit,
        /** Entries in the window the horizon is still withholding. */
        public bool $withheld,
    ) {}

    /** False means an entry that does not balance exists: reported, never thrown. */
    public function balances(): bool
    {
        return $this->totalDebit->equals($this->totalCredit);
    }
}
