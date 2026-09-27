<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * A schema that is really committed, for the tests that need two connections to
 * see the same rows.
 *
 * RefreshDatabase wraps each test in a transaction and rolls it back, which is
 * faster and isolates perfectly — but a second connection cannot see inside
 * that transaction, and `refresh materialized view` on the owner connection
 * would both miss the rows and block on the locks the open transaction holds.
 *
 * So these tests commit, and clean up after themselves: one truncate of
 * `tenants`, which cascades to every tenant-scoped table, plus a refresh that
 * empties the snapshot for whatever runs next.
 */
trait CommitsToDatabase
{
    private static bool $schemaReady = false;

    /**
     * Called from the test's own beforeEach: Pest's Testable already defines
     * setUp, so a trait cannot take it over.
     */
    protected function useCommittedSchema(): void
    {
        if (! self::$schemaReady) {
            // The application role is provisioning, not schema: it has to
            // exist before anything connects with it.
            $this->artisan('ventpay:provision-db')->assertSuccessful();
            $this->artisan('migrate:fresh', ['--database' => 'pgsql_owner'])->assertSuccessful();

            self::$schemaReady = true;
        }

        $this->clearCommittedData();
    }

    /**
     * Called from the test's own afterEach. Anything left committed here would
     * be visible to every test that follows, including the ones that assume a
     * rolled-back, empty database.
     */
    protected function clearCommittedData(): void
    {
        $owner = DB::connection('pgsql_owner');

        // Cascades to workspace_members, service_clients, idempotency_keys,
        // audit_logs, outbox_events and the journal — everything with a
        // tenant_id. The seeded reference tables (currencies, ledger_accounts)
        // have none and stay.
        // Delete rather than truncate: the catalogue tables refuse TRUNCATE
        // on purpose (a published version's rows are not disposable), and a
        // tenant delete cascades through products → plans → plan_versions.
        $owner->statement("select set_config('ventpay.retention_purge', 'on', false)");

        try {
            $owner->table('tenants')->delete();
        } finally {
            $owner->statement("select set_config('ventpay.retention_purge', '', false)");
        }

        // The gateway tables have no tenant_id, so the cascade above does not
        // reach them — which is the same property that makes them useful and
        // the same one that would leave a committed event visible to every
        // test that follows.
        $owner->table('gateway_event_processing')->delete();
        $owner->table('gateway_events')->delete();
        // Same property, same consequence: a maintenance run has no tenant,
        // so nothing above carries it away.
        $owner->table('maintenance_runs')->delete();

        $owner->statement('refresh materialized view ledger_balances_snapshot');
    }
}
