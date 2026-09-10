<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\AccountBalance;
use Illuminate\Support\Carbon;

/**
 * The read model over the ledger: balances as of the last refresh.
 *
 * A Query, so reporting and admin may cross the module boundary to read it
 * without going through the journal itself. Writing stays behind Ledger.
 */
interface LedgerBalances
{
    /**
     * @return list<AccountBalance>
     */
    public function all(): array;

    /**
     * Null when the account has no lines in that currency — which is not the
     * same statement as a zero balance, and a report may only make the second
     * one when it is true.
     */
    public function forAccount(string $accountCode, string $currency): ?AccountBalance;

    /**
     * When this tenant's balances were last built. Null when they never were.
     */
    public function refreshedAt(): ?Carbon;

    /**
     * True while these numbers may not be presented as official — either the
     * chart of accounts is still awaiting approval (HUMAN-QUEUE #1) or the
     * snapshot has not been built yet.
     */
    public function isProvisional(): bool;
}
