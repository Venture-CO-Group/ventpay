<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;

/**
 * A clean schema, and no transaction wrapped around the test.
 *
 * `RefreshDatabase` wraps every test in one transaction and rolls it back,
 * which is right for almost everything and wrong for measuring the billing
 * run: the run opens a transaction per subscription, those become savepoints
 * inside the outer one, and Laravel does not release a savepoint when a
 * nested transaction commits. Ten thousand of them exhaust Postgres's
 * subtransaction slots and the run dies of "out of shared memory" — a failure
 * of the harness that production never has, and one that would hide whatever
 * the measurement was for.
 *
 * Slower, because the schema is rebuilt rather than rolled back. Only the
 * nightly measurements pay that.
 */
trait RebuildsSchemaWithoutTransaction
{
    protected function setUpRebuildsSchemaWithoutTransaction(): void
    {
        Artisan::call('ventpay:provision-db');

        Artisan::call('migrate:fresh', [
            '--drop-views' => false,
            '--drop-types' => false,
            '--seed' => false,
            '--database' => 'pgsql_owner',
            '--force' => true,
        ]);
    }
}
