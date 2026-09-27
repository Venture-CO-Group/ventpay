<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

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

        // AND AFTERWARDS, which the first version did not do — it rebuilt the
        // schema before ITSELF and left everything it wrote standing for
        // whatever ran next. That is invisible while the order happens to put
        // these tests last, and it stops being invisible the day somebody adds
        // a test directory whose name sorts earlier: the M5.1 admin tests did
        // exactly that, and a green suite went red on a duplicate tenant slug
        // committed hours earlier by a different file.
        //
        // One delete of `tenants`, which cascades through every tenant-scoped
        // table — the same shape `CommitsToDatabase` already uses, for the
        // same reason.
        $this->beforeApplicationDestroyed(function (): void {
            // Said out loud: a tenant with accounting records is kept unless
            // the session declares a retention purge (M6.6c).
            DB::connection('pgsql_owner')->statement("select set_config('ventpay.retention_purge', 'on', false)");

            try {
                DB::connection('pgsql_owner')->table('tenants')->delete();
            } finally {
                DB::connection('pgsql_owner')->statement("select set_config('ventpay.retention_purge', '', false)");
            }
        });
    }
}
