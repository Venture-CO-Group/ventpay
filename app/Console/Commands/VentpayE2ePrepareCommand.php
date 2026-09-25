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

        foreach ([
            ['ventpay:provision-db', []],
            ['migrate:fresh', ['--database' => 'pgsql_owner', '--force' => true]],
            ['db:seed', ['--class' => E2eSeeder::class, '--force' => true]],
        ] as [$command, $arguments]) {
            if ($this->call($command, $arguments) !== self::SUCCESS) {
                return self::FAILURE;
            }
        }

        $this->info("E2E database {$name} is ready.");

        return self::SUCCESS;
    }
}
