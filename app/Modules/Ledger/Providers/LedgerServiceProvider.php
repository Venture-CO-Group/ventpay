<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Providers;

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\LedgerBalances;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Infrastructure\DatabaseLedgerBalances;
use App\Modules\Ledger\Infrastructure\DatabaseReconciliation;
use App\Modules\Ledger\Infrastructure\LedgerPoster;
use App\Modules\Ledger\Infrastructure\ProviderLedger;
use App\Providers\ModuleServiceProvider;

/**
 * Ledger module — Chart of accounts, double entry journal, balances and reconciliation.
 */
final class LedgerServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        // Scoped, so one command shares one fetch of the provider's ledger and
        // a queue worker starts clean between jobs. Left to the container's
        // default the memo would live exactly as long as whatever object
        // happened to hold it, which is not a lifetime anybody chose.
        $this->app->scoped(ProviderLedger::class);
    }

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
