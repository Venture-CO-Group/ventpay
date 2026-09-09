<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Providers;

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
        return [];
    }
}
