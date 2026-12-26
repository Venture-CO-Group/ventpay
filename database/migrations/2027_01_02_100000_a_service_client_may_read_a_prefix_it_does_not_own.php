<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A read-only companion client on a prefix another client owns (2026-12-26).
 *
 * `service_clients_tenant_customer_ref_prefix_unique` let ONE live client
 * hold a prefix per tenant. ventSSO has to read the licences of ventHub's own
 * `venthub:` customers, and a second, differently named prefix cannot see
 * them. So the prefix keeps its one owner, and beside it any number of
 * strictly read-only readers (`PrefixRole`):
 *
 * - `prefix_role` — `owner` (every row that exists today: they all claimed
 *   their prefix as owners) or `reader`. `not null default 'owner'` in one
 *   statement: on Postgres 11+ a constant default is metadata only — no table
 *   rewrite, no backfill pass — so it is the expand step and the backfill at
 *   once, with no window in which a row has no role.
 * - the unique index now counts owners only. Built under a new name first,
 *   then swapped: the migration's own transaction never leaves the table
 *   without one. The name stays the one `DatabaseServiceClients` maps to
 *   `CustomerRefPrefixTaken`.
 * - the row's own boundary holds the application's rules too, the way a
 *   CHECK always backs one in this schema: a reader has a prefix, and every
 *   scope it holds is a string ending in `.read` (`ServiceScope::readOnly()`).
 *
 * Expand-only: nothing is dropped, no row changes meaning. RLS is per row and
 * the policy does not name columns, so it needs nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table service_clients add column prefix_role varchar(16) not null default 'owner'");

        DB::statement(
            "alter table service_clients add constraint service_clients_prefix_role_is_known
             check (prefix_role in ('owner', 'reader'))"
        );

        DB::statement(
            "alter table service_clients add constraint service_clients_reader_has_a_prefix
             check (prefix_role = 'owner' or customer_ref_prefix is not null)"
        );

        // `@.type() != "string"` first: `like_regex` on a non-string is an
        // error that lax mode swallows into "unknown", which `!` would not
        // turn into a match — a number in the array would slip through.
        DB::statement(
            "alter table service_clients add constraint service_clients_reader_scopes_are_read_only
             check (
                 prefix_role = 'owner'
                 or (
                     jsonb_typeof(scopes) = 'array'
                     and not jsonb_path_exists(scopes, '\$[*] ? (@.type() != \"string\" || !(@ like_regex \"[.]read\$\"))')
                 )
             )"
        );

        DB::statement(
            "create unique index service_clients_tenant_customer_ref_prefix_owner_unique
             on service_clients (tenant_id, customer_ref_prefix)
             where customer_ref_prefix is not null and revoked_at is null and prefix_role = 'owner'"
        );
        DB::statement('drop index service_clients_tenant_customer_ref_prefix_unique');
        DB::statement(
            'alter index service_clients_tenant_customer_ref_prefix_owner_unique
             rename to service_clients_tenant_customer_ref_prefix_unique'
        );
    }

    /**
     * Refuses — the old index cannot be built — while a reader shares a live
     * prefix with its owner: revoke the reader first. Rolling back must not
     * quietly turn a reader into a second owner, nor drop it.
     */
    public function down(): void
    {
        DB::statement(
            'create unique index service_clients_tenant_customer_ref_prefix_any_unique
             on service_clients (tenant_id, customer_ref_prefix)
             where customer_ref_prefix is not null and revoked_at is null'
        );
        DB::statement('drop index service_clients_tenant_customer_ref_prefix_unique');
        DB::statement(
            'alter index service_clients_tenant_customer_ref_prefix_any_unique
             rename to service_clients_tenant_customer_ref_prefix_unique'
        );

        DB::statement('alter table service_clients drop constraint service_clients_reader_scopes_are_read_only');
        DB::statement('alter table service_clients drop constraint service_clients_reader_has_a_prefix');
        DB::statement('alter table service_clients drop constraint service_clients_prefix_role_is_known');
        DB::statement('alter table service_clients drop column prefix_role');
    }
};
