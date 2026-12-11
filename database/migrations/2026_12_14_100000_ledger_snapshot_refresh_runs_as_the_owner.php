<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The balance snapshot is refreshed by a function that runs as the owner
 * (HUMAN-QUEUE #11).
 *
 * Only a materialized view's owner may refresh it, and the scheduler runs as
 * the application role: the owner's password lives in the ops container only
 * (two DB roles, CLAUDE.md 13.). So in production every scheduled refresh
 * failed from the first deploy on, and the snapshot stood still. Giving the
 * scheduler the owner's password would undo the split; this function does the
 * one thing the scheduler needs, as the owner, and nothing else:
 *
 * - SECURITY DEFINER with a fixed search_path, so a caller cannot redirect
 *   what it resolves;
 * - no argument reaches SQL but a boolean, and it returns only the time of
 *   the refresh (null when another refresh holds the lock) — no row, count or
 *   tenant crosses back to the caller;
 * - a blocking refresh (ACCESS EXCLUSIVE) only for the owner itself;
 * - EXECUTE is revoked from PUBLIC and granted to the application role only;
 * - it refuses to refresh when the owner itself cannot see every tenant's
 *   lines (the `ledger_snapshot_refresh` policy is missing or narrowed): an
 *   RLS-filtered refresh would write confident zeroes.
 *
 * Run as the owner, never as the application role (a function is owned by
 * whoever creates it, and SECURITY DEFINER runs as that owner).
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = $this->appRole();

        /** @var object{me: string} $role */
        $role = DB::selectOne('select current_user as me');

        if ($role->me === $app) {
            throw new RuntimeException('Refusing to create an owner-run function as the application role. Use --database=pgsql_owner.');
        }

        // The function must belong to the snapshot's owner — the one role that
        // may refresh it and that the refresh policy names. A third role
        // (a superuser, say) would make a more powerful definer than needed.
        /** @var object{owner: string}|null $snapshot */
        $snapshot = DB::selectOne("select pg_get_userbyid(relowner) as owner from pg_class where oid = 'public.ledger_balances_snapshot'::regclass");

        if ($snapshot === null || $snapshot->owner !== $role->me) {
            throw new RuntimeException('Refusing to create the refresh function as a role that does not own ledger_balances_snapshot. Run as its owner.');
        }

        DB::unprepared(<<<'SQL'
            create or replace function public.refresh_ledger_balances_snapshot(blocking boolean default false)
            returns timestamptz
            language plpgsql
            security definer
            set search_path = pg_catalog, public, pg_temp
            set lock_timeout = '10s'
            as $fn$
            begin
                -- A blocking refresh takes ACCESS EXCLUSIVE and shuts every
                -- report out: only the owner itself (ops) may ask for one.
                if blocking and session_user::text <> current_user::text then
                    raise exception 'ledger_balances_snapshot: only the owner may run a blocking refresh';
                end if;

                -- One refresh at a time; a second caller does not queue up
                -- behind the first to rebuild the same rows.
                if not pg_try_advisory_xact_lock(pg_catalog.hashtext('ventpay.ledger_balances_snapshot')) then
                    return null;
                end if;

                if row_security_active('public.journal_lines') and not exists (
                    select 1 from pg_catalog.pg_policies
                     where schemaname = 'public'
                       and tablename = 'journal_lines'
                       and policyname = 'ledger_snapshot_refresh'
                       and permissive = 'PERMISSIVE'
                       and cmd in ('SELECT', 'ALL')
                       and qual = 'true'
                       and roles::text[] && array['public', current_user::text]
                ) then
                    raise exception 'ledger_balances_snapshot: the owner cannot read every tenant''s journal lines; refusing a refresh that would write zeroes';
                end if;

                if blocking then
                    refresh materialized view public.ledger_balances_snapshot;
                else
                    refresh materialized view concurrently public.ledger_balances_snapshot;
                end if;

                return pg_catalog.now();
            end
            $fn$
        SQL);

        DB::statement('revoke all on function public.refresh_ledger_balances_snapshot(boolean) from public');
        DB::statement("grant execute on function public.refresh_ledger_balances_snapshot(boolean) to {$app}");
    }

    public function down(): void
    {
        DB::statement('drop function if exists public.refresh_ledger_balances_snapshot(boolean)');
    }

    private function appRole(): string
    {
        $value = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $value) !== 1) {
            throw new RuntimeException("Refusing to use '{$value}' as a SQL identifier.");
        }

        return $value;
    }
};
