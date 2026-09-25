<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\E2eSeeder;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * Builds the database the browser tests run against: its own, `<name>_e2e`,
 * dropped to nothing, migrated, and seeded with EXAMPLE data.
 *
 * Refuses unless all three hold — testing environment, the e2e switch, and a
 * database name ending in `_e2e` — because this command's first act is
 * `migrate:fresh`, and pointed at the wrong database by a stray environment
 * variable it would erase it.
 */
final class VentpayE2ePrepareCommand extends Command
{
    protected $signature = 'ventpay:e2e-prepare';

    protected $description = 'Create, migrate and seed the end-to-end test database (testing only)';

    public function handle(DatabaseManager $database): int
    {
        $name = (string) config('database.connections.pgsql.database');

        if (! app()->environment('testing') || config('ventpay.e2e.enabled') !== true || ! str_ends_with($name, '_e2e')) {
            $this->error('Refused: needs APP_ENV=testing, VENTPAY_E2E=true and a database name ending in _e2e.');

            return self::FAILURE;
        }

        // The name above is only a config key. `migrate:fresh` runs on the
        // OWNER connection and the seeder on the default one — and either can
        // point elsewhere: a DB_URL / DB_OWNER_URL overrides the database at
        // connect time without config() showing it, and the owner connection
        // has its own name. Every one of them must be this `_e2e` database,
        // or nothing runs.
        $owner = (string) config('database.connections.pgsql_owner.database');

        if (config('database.default') !== 'pgsql'
            || filled(config('database.connections.pgsql.url'))
            || filled(config('database.connections.pgsql_owner.url'))
            || $owner !== $name) {
            $this->error('Refused: the default and the owner connection must both name '.$name.' directly (no DB_URL / DB_OWNER_URL).');

            return self::FAILURE;
        }

        // Created from the maintenance database, as the owner: the database
        // itself may not exist yet.
        config(['database.connections.e2e_admin' => array_merge(
            (array) config('database.connections.pgsql_owner'),
            ['database' => 'postgres'],
        )]);

        $exists = $database->connection('e2e_admin')->selectOne('select 1 as found from pg_database where datname = ?', [$name]);

        if ($exists === null) {
            // The name is checked above: it ends in _e2e and comes from config.
            $database->connection('e2e_admin')->statement('create database "'.str_replace('"', '', $name).'"');
        }

        $database->purge('e2e_admin');

        // And measured, not assumed: ask each connection where it is.
        foreach (['pgsql', 'pgsql_owner'] as $connection) {
            $database->purge($connection);
            $actual = (string) ($database->connection($connection)->selectOne('select current_database() as db')->db ?? '');

            if ($actual !== $name) {
                $this->error("Refused: connection {$connection} is on {$actual}, not {$name}.");

                return self::FAILURE;
            }
        }

        foreach ([
            ['ventpay:provision-db', []],
            ['migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]],
            ['db:seed', ['--class' => E2eSeeder::class, '--force' => true]],
            // The ledger screen reads materialized balances; built once, it
            // shows the chart of accounts instead of "not built yet".
            ['ventpay:refresh-ledger-balances', []],
        ] as [$command, $arguments]) {
            if ($this->call($command, $arguments) !== self::SUCCESS) {
                return self::FAILURE;
            }
        }

        $this->info("E2E database {$name} is ready.");

        return self::SUCCESS;
    }
}
