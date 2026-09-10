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

        $quoted = $connection->getPdo()->quote($password);

        try {
            $connection->statement(
                "do \$\$
                 begin
                   if not exists (select 1 from pg_roles where rolname = '{$role}') then
                     create role {$role} login password {$quoted} nosuperuser nocreatedb nocreaterole nobypassrls;
                   else
                     alter role {$role} login password {$quoted} nosuperuser nocreatedb nocreaterole nobypassrls;
                   end if;
                 end
                 \$\$"
            );

            $connection->statement("grant usage on schema public to {$role}");
            $connection->statement(
                "alter default privileges in schema public
                 grant select, insert, update, delete on tables to {$role}"
            );
            $connection->statement("grant select, insert, update, delete on all tables in schema public to {$role}");
        } catch (Throwable $e) {
            $this->components->error(
                "Could not provision the role {$role}: ".$e->getMessage()."\n"
                ."Create it out of band as a superuser:\n"
                ."  CREATE ROLE {$role} LOGIN PASSWORD '<DB_PASSWORD>' NOSUPERUSER NOBYPASSRLS;"
            );

            return self::FAILURE;
        }

        /** @var object{rolbypassrls: bool, rolsuper: bool}|null $check */
        $check = $connection->selectOne(
            'select rolbypassrls, rolsuper from pg_roles where rolname = ?',
            [$role]
        );

        if ($check === null || $check->rolbypassrls || $check->rolsuper) {
            $this->components->error("The role {$role} must have neither BYPASSRLS nor SUPERUSER.");

            return self::FAILURE;
        }

        $this->components->info("Database role {$role} is ready — no BYPASSRLS, no SUPERUSER.");

        return self::SUCCESS;
    }
}
