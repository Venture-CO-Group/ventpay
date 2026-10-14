<?php

declare(strict_types=1);

use App\Support\Database\LivemodePrecondition;
use App\Support\Database\ModePolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Test and live, kept apart by the database (ADR 0004, U2b — release B).
 *
 * Per mode-scoped table: the `livemode` default becomes the session variable,
 * and a RESTRICTIVE `mode_isolation` policy for the application role (see
 * `ModePolicy`). Neither rewrites a row: a default only affects later
 * inserts, and every existing row is already `false`, which U2a checked was
 * true of it.
 *
 * Release A's code already binds the variable with the tenant, to the
 * deployment's mode, so a running release-A instance keeps writing and
 * reading the test world once this lands — no ordering between code and
 * schema to get right.
 *
 * Then the ledger's reporting copy: a materialized view escapes row level
 * security altogether, so the snapshot gains `livemode` in its key and the
 * `ledger_balances` view filters on both variables, as it does on the tenant.
 *
 * One table per transaction with a 2 s lock timeout and a bounded retry, as in
 * U2a; the table list is frozen here, not read from config.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLES = [
        'customers', 'addresses', 'tax_identities', 'customer_billing_profiles', 'fiscal_buyers',
        'subscriptions', 'subscription_items', 'subscription_schedules', 'subscription_phases',
        'subscription_events', 'discounts', 'usage_records', 'usage_reference_digests', 'billing_runs',
        'billing_run_items', 'billing_documents', 'billing_document_lines', 'billing_document_credits',
        'invoice_previews', 'payment_methods', 'mandates', 'payments', 'payment_attempts', 'refunds',
        'disputes', 'gateway_customers', 'checkout_sessions', 'reconciliation_runs', 'reconciliation_items',
        'journal_entries', 'journal_lines', 'accounting_periods', 'dunning_processes', 'dunning_attempts',
        'tax_determinations', 'tax_evidences', 'vies_checks', 'fiscal_documents', 'fiscal_document_attempts',
        'token_wallets', 'token_transactions', 'token_allocations', 'token_compacted_keys',
        'entitlement_snapshots', 'payouts', 'webhook_endpoints', 'webhook_deliveries', 'outbox_events',
        'idempotency_keys', 'mail_dispatches',
    ];

    public function up(): void
    {
        $this->refuseApplicationRole();

        foreach (self::TABLES as $table) {
            $this->withLockRetry(fn () => ModePolicy::apply($table));
        }

        $this->withLockRetry(function (): void {
            DB::statement('drop view if exists ledger_balances');
            DB::statement('drop materialized view if exists ledger_balances_snapshot');
            $this->createSnapshot(withMode: true);
        });
    }

    public function down(): void
    {
        $this->refuseApplicationRole();

        // Not destructive — no column goes — but once a row is live, lifting
        // the policy would show it to every test-mode reader. Forward only.
        $live = LivemodePrecondition::anyLive(DB::connection(), self::TABLES);

        if ($live !== null) {
            throw new RuntimeException("Refusing to lift mode isolation: {$live} holds live rows.");
        }

        $this->withLockRetry(function (): void {
            DB::statement('drop view if exists ledger_balances');
            DB::statement('drop materialized view if exists ledger_balances_snapshot');
            $this->createSnapshot(withMode: false);
        });

        foreach (array_reverse(self::TABLES) as $table) {
            $this->withLockRetry(fn () => ModePolicy::remove($table));
        }
    }

    /**
     * The snapshot and its view, as `2026_09_10_130200` built them — plus the
     * mode in the key and the filter when `$withMode`.
     */
    private function createSnapshot(bool $withMode): void
    {
        $mode = $withMode ? 'l.livemode, ' : '';
        $groupMode = $withMode ? ', l.livemode' : '';

        DB::statement(<<<SQL
            create materialized view ledger_balances_snapshot as
            select
                l.tenant_id,
                {$mode}l.account_code,
                l.currency,
                sum(l.debit_minor)::bigint as debit_minor,
                sum(l.credit_minor)::bigint as credit_minor,
                (sum(l.debit_minor) - sum(l.credit_minor))::bigint as balance_minor,
                sum(case when l.debit_minor > 0 then l.huf_amount_minor else 0 end)::bigint
                    as huf_debit_minor,
                sum(case when l.credit_minor > 0 then l.huf_amount_minor else 0 end)::bigint
                    as huf_credit_minor,
                sum(case when l.debit_minor > 0 then l.huf_amount_minor else -l.huf_amount_minor end)::bigint
                    as huf_balance_minor,
                count(*)::bigint as line_count,
                max(l.created_at) as last_line_at,
                now() as refreshed_at
            from journal_lines l
            group by l.tenant_id{$groupMode}, l.account_code, l.currency
            with data
        SQL);

        DB::statement(
            'create unique index ledger_balances_snapshot_key
             on ledger_balances_snapshot (tenant_id, '.($withMode ? 'livemode, ' : '').'account_code, currency)'
        );

        $tenant = $this->identifier((string) Config::get('ventpay.tenancy.session_variable'), '.');
        $modeFilter = $withMode ? "\n              and livemode = ".ModePolicy::mode() : '';

        // security_barrier, as before: a caller-supplied function must not be
        // pushed below the filter.
        DB::statement(<<<SQL
            create view ledger_balances with (security_barrier = true) as
            select
                tenant_id, account_code, currency,
                debit_minor, credit_minor, balance_minor,
                huf_debit_minor, huf_credit_minor, huf_balance_minor,
                line_count, last_line_at, refreshed_at
            from ledger_balances_snapshot
            where tenant_id = nullif(current_setting('{$tenant}', true), '')::uuid{$modeFilter}
        SQL);

        DB::statement('grant select on ledger_balances to '.$this->identifier((string) Config::get('ventpay.tenancy.app_role')));
    }

    private function withLockRetry(Closure $work): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                DB::transaction(function () use ($work): void {
                    DB::statement("set local lock_timeout = '2s'");
                    $work();
                });

                return;
            } catch (QueryException $exception) {
                $retryable = in_array($exception->getCode(), ['55P03', '40P01'], true);

                if (! $retryable || $attempt >= 5) {
                    throw $exception;
                }

                usleep($attempt * 500_000);
            }
        }
    }

    /**
     * The policy is granted to a named role, but the snapshot is read by
     * whoever owns it: the application role must not end up its owner.
     */
    private function refuseApplicationRole(): void
    {
        $me = (string) DB::selectOne('select current_user as me')->me;

        if ($me === (string) Config::get('ventpay.tenancy.app_role')) {
            throw new RuntimeException('Refusing to migrate as the application role. Use --database=pgsql_owner.');
        }
    }

    private function identifier(string $value, string $extra = ''): string
    {
        if (preg_match('/^[a-z_][a-z0-9_'.preg_quote($extra, '/').']*$/', $value) !== 1) {
            throw new RuntimeException("Refusing to use '{$value}' as a SQL identifier.");
        }

        return $value;
    }
};
