<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Rebuilds the `ledger_balances_snapshot` materialized view.
 *
 * On the owner connection, because only the owner of a materialized view may
 * refresh it — and because the refresh has to read every tenant's lines, which
 * is a thing the application role must never be able to do.
 *
 * Concurrently by default: a plain refresh takes an ACCESS EXCLUSIVE lock and
 * blocks every reporting query for its duration.
 */
final class VentpayRefreshLedgerBalancesCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:refresh-ledger-balances
        {--connection=pgsql_owner : The owner connection to run as}
        {--blocking : Refresh with a lock instead of concurrently}';

    /** @var string */
    protected $description = 'Rebuild the materialized ledger balances';

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $connection = $database->connection($connectionName);

        if (! $this->canSeeEveryTenant($connection)) {
            // The failure this prevents is the quiet one: a connection that
            // row level security applies to sees no journal lines at all, and
            // the refresh would then write a snapshot in which every balance
            // is zero — a report full of confident, wrong numbers.
            $this->components->error(
                "The '{$connectionName}' connection cannot read every tenant's journal lines, so a "
                .'refresh would empty the snapshot. Run this on the owner connection.'
            );

            return self::FAILURE;
        }

        $connection->statement(
            'refresh materialized view '
            .($this->option('blocking') ? '' : 'concurrently ')
            .'ledger_balances_snapshot'
        );

        /** @var object{rows: int|string, tenants: int|string, refreshed_at: string|null} $summary */
        $summary = $connection->selectOne(
            'select count(*) as rows, count(distinct tenant_id) as tenants, max(refreshed_at) as refreshed_at
             from ledger_balances_snapshot'
        );

        $this->components->info(sprintf(
            'Refreshed %d balance row(s) across %d tenant(s)%s.',
            (int) $summary->rows,
            (int) $summary->tenants,
            $summary->refreshed_at === null ? '' : ' at '.$summary->refreshed_at
        ));

        return self::SUCCESS;
    }

    /**
     * Whether this connection's role reads journal_lines unfiltered.
     *
     * Either row level security is not active for this role on that table, or
     * the explicit refresh policy grants it every row. Anything else and the
     * refresh would see a subset — which for a snapshot means wrong totals
     * rather than missing rows, so it must not run.
     */
    private function canSeeEveryTenant(Connection $connection): bool
    {
        /** @var object{unrestricted: bool, policy_present: bool}|null $visibility */
        $visibility = $connection->selectOne(<<<'SQL'
            select
                -- The built-in answer to exactly this question, and the only
                -- form of it that is about the connection rather than about
                -- the table: it accounts for superuser, BYPASSRLS, ownership
                -- and FORCE together.
                not row_security_active('journal_lines') as unrestricted,
                exists (
                    select 1 from pg_policies
                     where schemaname = 'public'
                       and tablename = 'journal_lines'
                       and policyname = 'ledger_snapshot_refresh'
                       and permissive = 'PERMISSIVE'
                       and cmd in ('SELECT', 'ALL')
                       -- `using (true)`: a narrowed policy under this name
                       -- would let a subset through and read as a pass.
                       and qual = 'true'
                       and (roles::text[] && array['public', current_user::text])
                ) as policy_present
        SQL);

        if ($visibility === null) {
            return false;
        }

        return $visibility->unrestricted || $visibility->policy_present;
    }
}
