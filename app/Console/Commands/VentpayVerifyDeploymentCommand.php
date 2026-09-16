<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Checks the things about a deployment that only the deployment can answer.
 *
 * Every item here is a HUMAN-QUEUE entry that no test can close, because the
 * answer lives in the database the application will actually run against — not
 * in the repository, and not in CI, where the role happens to be a superuser
 * and every privilege question answers itself.
 *
 * Run it against production BEFORE deploying. A failure here is a deployment
 * that would have stopped halfway, found at a time when stopping is free.
 */
final class VentpayVerifyDeploymentCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:verify-deployment {--connection=pgsql_owner : The connection migrations run as}';

    /** @var string */
    protected $description = 'Check what only a real deployment can answer (HUMAN-QUEUE #11, #49).';

    public function handle(): int
    {
        $failed = 0;

        $failed += $this->check(
            'btree_gist extension (HUMAN-QUEUE #49)',
            fn (): ?string => $this->canCreateExtension(),
        );

        $failed += $this->check(
            'the application role has no BYPASSRLS',
            fn (): ?string => $this->applicationRoleIsBounded(),
        );

        $failed += $this->check(
            'the application role cannot write tax rates',
            fn (): ?string => $this->taxRatesAreReadOnly(),
        );

        if ($failed > 0) {
            $this->error("{$failed} check(s) failed. Deploying now would stop partway.");

            return self::FAILURE;
        }

        $this->info('The deployment can do what the migrations will ask of it.');

        return self::SUCCESS;
    }

    /**
     * @param  callable(): ?string  $check  null when it passes, the reason when it does not
     */
    private function check(string $name, callable $check): int
    {
        try {
            $problem = $check();
        } catch (Throwable $e) {
            $problem = $e->getMessage();
        }

        if ($problem === null) {
            $this->line("  ok    {$name}");

            return 0;
        }

        $this->line("  FAIL  {$name}");
        $this->line("        {$problem}");

        return 1;
    }

    private function canCreateExtension(): ?string
    {
        $connection = $this->database();

        /** @var object{installed: bool}|null $installed */
        $installed = $connection->selectOne(
            "select true as installed from pg_extension where extname = 'btree_gist'"
        );

        if ($installed !== null) {
            return null;
        }

        // Not installed, so the migration will try to create it. PostgreSQL 17
        // marks btree_gist as trusted, which means CREATE on the database is
        // enough and superuser is not — but that CREATE has to actually be
        // there, and in a managed service it often is not.
        /** @var object{allowed: bool}|null $allowed */
        $allowed = $connection->selectOne(
            'select has_database_privilege(current_user, current_database(), ?) as allowed',
            ['CREATE']
        );

        if ($allowed?->allowed === true) {
            return null;
        }

        return 'The tax rate table forbids overlapping validity periods with an exclusion constraint, '
            .'which needs btree_gist. This role cannot create it and it is not installed — ask the '
            .'database provider to install it, or the migration will stop.';
    }

    private function applicationRoleIsBounded(): ?string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        /** @var object{rolbypassrls: bool, rolsuper: bool}|null $row */
        $row = $this->database()->selectOne(
            'select rolbypassrls, rolsuper from pg_roles where rolname = ?',
            [$role]
        );

        if ($row === null) {
            return "The application role '{$role}' does not exist on this database.";
        }

        if ($row->rolsuper) {
            return "The application role '{$role}' is a superuser, so row level security does not apply to "
                .'it and the tenancy boundary is decoration.';
        }

        return $row->rolbypassrls
            ? "The application role '{$role}' has BYPASSRLS. Every tenant can read every other tenant."
            : null;
    }

    private function taxRatesAreReadOnly(): ?string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        /** @var object{granted: bool}|null $row */
        $row = $this->database()->selectOne(
            'select has_table_privilege(?, ?, ?) as granted',
            [$role, 'tax_rates', 'insert']
        );

        return $row?->granted === true
            ? "The application role '{$role}' can write tax rates. The table is global: one tenant's bug "
                .'would change every tenant\'s VAT.'
            : null;
    }

    private function database(): ConnectionInterface
    {
        $name = $this->option('connection');

        return DB::connection(is_string($name) && $name !== '' ? $name : 'pgsql_owner');
    }
}
