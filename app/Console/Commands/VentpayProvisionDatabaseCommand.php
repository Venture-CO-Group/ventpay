<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Creates the database role the application connects as.
 *
 * This is provisioning, not a migration: the application role has to exist
 * before anything can connect with it, and a migration runs on a connection
 * that already exists. It runs on the owner connection, is idempotent, and
 * never grants BYPASSRLS or SUPERUSER — either would make row level security,
 * and therefore tenant isolation, decoration.
 */
final class VentpayProvisionDatabaseCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:provision-db
        {--connection=pgsql_owner : The owner connection to run as}';

    /** @var string */
    protected $description = 'Create or update the restricted database role the application connects as';

    public function handle(DatabaseManager $database): int
    {
        $role = (string) config('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            $this->components->error("Refusing to use '{$role}' as a role name.");

            return self::FAILURE;
        }

        $password = (string) config('database.connections.pgsql.password');

        if ($password === '' && $this->getLaravel()->environment('production')) {
            $this->components->error(
                'DB_PASSWORD is empty. The application role needs a password outside development.'
            );

            return self::FAILURE;
        }

        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $connection = $database->connection($connectionName);

        if ($connection->getDriverName() !== 'pgsql') {
            $this->components->error('ventPay requires PostgreSQL.');

            return self::FAILURE;
        }

        $connection->statement('select set_config(?, ?, false)', ['ventpay.provision_role', $role]);
        $connection->statement('select set_config(?, ?, false)', ['ventpay.provision_password', $password]);

        try {
            // The role name and the password are bound parameters, and the DDL
            // is assembled by the server through format(%I, %L). Interpolating
            // either into SQL puts the password into the statement text, which
            // is where an exception message and the server log read it from.
            $exists = $connection->selectOne('select 1 as ok from pg_roles where rolname = ?', [$role]);

            $verb = $exists === null ? 'create' : 'alter';

            $connection->statement(
                "do \$ventpay\$
                 declare
                   statement text;
                 begin
                   statement := format(
                     '{$verb} role %I login password %L nosuperuser nocreatedb nocreaterole nobypassrls noreplication',
                     current_setting('ventpay.provision_role'),
                     current_setting('ventpay.provision_password')
                   );
                   execute statement;
                 end
                 \$ventpay\$"
            );

            // Grants stay explicit and per table. An ALTER DEFAULT PRIVILEGES
            // here would hand DML on every future table to the application
            // role, turning "a table without a policy is invisible" into "a
            // table without a policy is world-readable across tenants" — and
            // it would pre-grant UPDATE and DELETE to the append-only ledger
            // and audit tables of M0.4 and M0.5.
            $connection->statement("grant usage on schema public to {$role}");

            // Convergent, not additive: an earlier version granted DML on every
            // future table through ALTER DEFAULT PRIVILEGES, and that state
            // outlives the code that created it. Revoking here means running
            // this command fixes a database provisioned by the old version.
            $connection->statement(
                "alter default privileges in schema public revoke all on tables from {$role}"
            );
            // Per-table grants belong to the migrations, which re-issue them
            // on a fresh schema. Revoking them here would strip the running
            // application of the access its migration just granted.
        } catch (Throwable $e) {
            // Never $e->getMessage(): Laravel puts the whole statement in it.
            $this->components->error(
                "Could not provision the role {$role} (SQLSTATE ".($e->getCode() ?: 'unknown').").\n"
                ."Create it out of band as a superuser:\n"
                ."  CREATE ROLE {$role} LOGIN PASSWORD '<DB_PASSWORD>' NOSUPERUSER NOBYPASSRLS NOREPLICATION;"
            );

            return self::FAILURE;
        }

        /** @var object{rolbypassrls: bool, rolsuper: bool, rolreplication: bool, memberships: int}|null $check */
        $check = $connection->selectOne(
            'select r.rolbypassrls, r.rolsuper, r.rolreplication,
                    (select count(*) from pg_auth_members m where m.member = r.oid) as memberships
             from pg_roles r where r.rolname = ?',
            [$role]
        );

        if ($check === null) {
            $this->components->error("The role {$role} does not exist after provisioning.");

            return self::FAILURE;
        }

        // Two bits are not enough: REPLICATION reads the whole cluster, and a
        // membership in pg_read_server_files or pg_execute_server_program is
        // worth more than SUPERUSER to an attacker.
        if ($check->rolbypassrls || $check->rolsuper || $check->rolreplication || (int) $check->memberships > 0) {
            $this->components->error(
                "The role {$role} must have no BYPASSRLS, SUPERUSER or REPLICATION, and no role memberships."
            );

            return self::FAILURE;
        }

        $connection->statement('select set_config(?, ?, false)', ['ventpay.provision_password', '']);

        $this->components->info("Database role {$role} is ready — no BYPASSRLS, SUPERUSER, REPLICATION or memberships.");

        return self::SUCCESS;
    }
}
