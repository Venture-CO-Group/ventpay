<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Providers;

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\LedgerBalances;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Infrastructure\DatabaseLedgerBalances;
use App\Modules\Ledger\Infrastructure\DatabaseReconciliation;
use App\Modules\Ledger\Infrastructure\LedgerPoster;
use App\Providers\ModuleServiceProvider;

/**
 * Ledger module — Chart of accounts, double entry journal, balances and reconciliation.
 */
final class LedgerServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            Ledger::class => LedgerPoster::class,
            LedgerBalances::class => DatabaseLedgerBalances::class,
            Reconciliation::class => DatabaseReconciliation::class,
        ];
    }
}
