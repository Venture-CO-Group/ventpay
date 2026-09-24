<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\AccountingPeriod;
use App\Modules\Ledger\Domain\LedgerAccount;

/**
 * The ledger's reference data for the admin screen: the chart of accounts and
 * the closed months. The entries themselves come through `Journal`, the
 * balances through `LedgerBalances` — both existed, and the screen uses them
 * rather than a second reader of the same tables.
 */
interface LedgerBrowse
{
    /**
     * The whole chart, by code. Not tenant-scoped: every tenant posts against
     * the same chart.
     *
     * @return list<LedgerAccount>
     */
    public function accounts(): array;

    /**
     * This tenant's closed months, newest first.
     *
     * @return list<AccountingPeriod>
     */
    public function periods(): array;
}
