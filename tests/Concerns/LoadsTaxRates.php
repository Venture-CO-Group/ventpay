<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Loading tax rates in a test, the way a real load would do it.
 *
 * Through the OWNER connection, because the application role has no insert on
 * `tax_rates` and should not: the table is global — one row changes every
 * tenant's VAT — and filling it is a human act with a source against each row
 * (HUMAN-QUEUE #45).
 *
 * That connection is outside the transaction the test suite wraps each test in,
 * so the rows survive into the next test. Harmless until M3.2 added an
 * exclusion constraint against overlapping validity periods, at which point the
 * leak became a conflict — which is the constraint doing its job on the test
 * suite. Hence the clearing below.
 *
 * A trait rather than a global function in one of the test files: the Tax tests
 * shared one of those for a while, and a file that depends on another file's
 * helper fails the moment somebody runs it on its own.
 */
trait LoadsTaxRates
{
    /**
     * Laravel calls this for every trait a test uses, so no test has to
     * remember. One that forgot would get a failure whose cause is in another
     * test file — the worst kind to chase.
     */
    protected function setUpLoadsTaxRates(): void
    {
        $this->clearTaxRates();
    }

    /**
     * Not in tearDown, and this is a trap worth naming.
     *
     * Clearing on the way out looks tidier and deadlocks: the owner connection
     * is outside the transaction the suite wraps each test in, so a DELETE
     * issued there waits on the still-open test transaction, which is holding
     * uncommitted tax_determinations rows that reference these rates by foreign
     * key. Neither side can move. The suite hangs rather than failing, which is
     * the worst way for a test helper to be wrong.
     *
     * Clearing on the way IN is enough: by then the previous test's transaction
     * has been rolled back and nothing references anything. What that does not
     * give is a clean table for a test that does NOT use this trait — so a
     * contract test must not read this table and call it production data. The
     * one that used to is now driven by its own fixtures.
     */
    protected function clearTaxRates(): void
    {
        $this->ownedTaxRates()->delete();
    }

    protected function loadTaxRate(
        string $country,
        string $kind,
        int $bps,
        string $from = '2020-01-01',
        ?string $to = null,
        ?string $code = null,
    ): string {
        $id = (string) Str::uuid();

        $this->ownedTaxRates()->insert([
            'id' => $id,
            'country' => $country,
            'kind' => $kind,
            // v1.36.0: the refined key within a kind (`reduced_5`, `reduced_18`); only sent when given,
            // so a test of the schema before the column exists is not broken by the helper.
            ...($code === null ? [] : ['code' => $code]),
            'rate_bps' => $bps,
            'valid_from' => $from,
            'valid_to' => $to,
            'source' => 'teszt',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    protected function ownedTaxRates(): Builder
    {
        return DB::connection('pgsql_owner')->table('tax_rates');
    }
}
