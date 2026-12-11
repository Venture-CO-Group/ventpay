<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * Rebuilds the `ledger_balances_snapshot` materialized view.
 *
 * Through `refresh_ledger_balances_snapshot()`, a SECURITY DEFINER function
 * owned by the schema owner (HUMAN-QUEUE #11): only the owner may refresh the
 * view and read every tenant's lines, and the scheduler runs as the
 * application role, which has neither the owner's password nor those rights.
 * The function refuses when the owner itself cannot see every tenant — a
 * filtered refresh would write a snapshot of confident zeroes — and returns
 * only the time of the refresh.
 *
 * Concurrently by default: a plain refresh takes an ACCESS EXCLUSIVE lock and
 * blocks every reporting query for its duration.
 */
final class VentpayRefreshLedgerBalancesCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:refresh-ledger-balances
        {--connection=pgsql : The connection to call the refresh function on}
        {--blocking : Refresh with a lock instead of concurrently}';

    /** @var string */
    protected $description = 'Rebuild the materialized ledger balances';

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');

        /** @var object{refreshed_at: string} $result */
        $result = $database->connection($connectionName)->selectOne(
            'select refresh_ledger_balances_snapshot(?) as refreshed_at',
            [(bool) $this->option('blocking')]
        );

        $this->components->info('Refreshed the ledger balances at '.$result->refreshed_at.'.');

        return self::SUCCESS;
    }
}
