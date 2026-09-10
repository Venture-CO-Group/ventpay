<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Account balances, materialized.
 *
 * Summing the journal on every report is the honest answer and stays the
 * authoritative one — `Ledger::balance()` still reads the lines. This is the
 * reporting copy: one row per tenant, account and currency, refreshed by
 * `ventpay:refresh-ledger-balances`, carrying its own `refreshed_at` so a
 * reader can see how old the number is instead of assuming it is current.
 *
 * The shape is set by one fact: **row level security does not apply to a
 * materialized view.** A matview the application role could read would hand it
 * every tenant's balances, policy or no policy. So the snapshot stays owner
 * only, and the application role reads `ledger_balances`, a view that filters
 * on the same session variable the policies use.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The policy below is created for whoever runs this migration. That is
        // the owner in every path we control — but if the application role
        // ever ran it, the same statement would give *that* role a permissive
        // `using (true)` policy on journal_lines, which ORs with
        // tenant_isolation and opens the journal across tenants. The role is
        // implicit in `current_user`, so the guard has to be explicit.
        $this->refuseApplicationRole();

        // The refresh reads every tenant's lines, and it runs as the owner —
        // which journal_lines FORCE ROW LEVEL SECURITY does not exempt. On a
        // managed database, where the owner is not a superuser, the refresh
        // would otherwise see nothing and quietly write a snapshot in which
        // every balance is zero. An explicit read-only policy for the owner
        // makes that deterministic instead: the boundary that matters is the
        // application role, which this does not touch.
        DB::statement(
            'create policy ledger_snapshot_refresh on journal_lines
             for select to current_user using (true)'
        );

        DB::statement(<<<'SQL'
            create materialized view ledger_balances_snapshot as
            select
                l.tenant_id,
                l.account_code,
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
                -- Evaluated at every refresh, so each row says when it was
                -- built. A reporting number without its age gets read as
                -- current, and this one is not.
                now() as refreshed_at
            from journal_lines l
            group by l.tenant_id, l.account_code, l.currency
            with data
        SQL);

        // REFRESH ... CONCURRENTLY needs a unique index, and concurrently is
        // what keeps a refresh from locking every reporting query out.
        DB::statement(
            'create unique index ledger_balances_snapshot_key
             on ledger_balances_snapshot (tenant_id, account_code, currency)'
        );

        // security_barrier: without it the planner may push a caller-supplied
        // function below the tenant filter, and a leaky function is then a way
        // to read another tenant's rows.
        DB::statement(<<<SQL
            create view ledger_balances with (security_barrier = true) as
            select
                tenant_id, account_code, currency,
                debit_minor, credit_minor, balance_minor,
                huf_debit_minor, huf_credit_minor, huf_balance_minor,
                line_count, last_line_at, refreshed_at
            from ledger_balances_snapshot
            where tenant_id = nullif(current_setting('{$this->sessionVariable()}', true), '')::uuid
        SQL);

        // Read only, and only through the view: no grant on the snapshot.
        DB::statement('grant select on ledger_balances to '.$this->appRole());
    }

    public function down(): void
    {
        DB::statement('drop view if exists ledger_balances');
        DB::statement('drop materialized view if exists ledger_balances_snapshot');
        DB::statement('drop policy if exists ledger_snapshot_refresh on journal_lines');
    }

    private function refuseApplicationRole(): void
    {
        /** @var object{me: string} $role */
        $role = DB::selectOne('select current_user as me');

        if ($role->me === $this->appRole()) {
            throw new RuntimeException(
                'Refusing to migrate as the application role: this migration grants a policy to '
                .'whoever runs it. Use --database=pgsql_owner.'
            );
        }
    }

    private function appRole(): string
    {
        return $this->identifier((string) Config::get('ventpay.tenancy.app_role'));
    }

    private function sessionVariable(): string
    {
        return $this->identifier((string) Config::get('ventpay.tenancy.session_variable'), '.');
    }

    private function identifier(string $value, string $extra = ''): string
    {
        $pattern = '/^[a-z_][a-z0-9_'.preg_quote($extra, '/').']*$/';

        if (preg_match($pattern, $value) !== 1) {
            throw new RuntimeException("Refusing to use '{$value}' as a SQL identifier.");
        }

        return $value;
    }
};
