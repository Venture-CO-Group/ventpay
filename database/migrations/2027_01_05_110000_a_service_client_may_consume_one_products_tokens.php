<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A companion client that uses ONE product's tokens (M6.15).
 *
 * ventHub owns the `venthub:` customers and sells to them; ventStudio takes
 * the AI credits those customers use, and nothing else. `tokens.write` would
 * also let it grant tokens for free and place orders, so the role has its own
 * closed scope list and names the one product it is bound to
 * (`PrefixRole::Consumer`).
 *
 * The rows' own boundary, as for readers: the scopes of a consumer are out of
 * a closed list, a consumer names a product, and nobody else does. Expand
 * only: no existing row changes meaning, and the swapped checks hold for every
 * row there is (they only learn a role no row has yet).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table service_clients add column consumes_product varchar(64)');

        DB::statement('alter table service_clients drop constraint service_clients_prefix_role_is_known');
        DB::statement(
            "alter table service_clients add constraint service_clients_prefix_role_is_known
             check (prefix_role in ('owner', 'reader', 'consumer'))"
        );

        $this->readerScopes("prefix_role in ('owner', 'consumer')");

        DB::statement(
            "alter table service_clients add constraint service_clients_consumer_scopes_are_closed
             check (
                 prefix_role <> 'consumer'
                 or (jsonb_typeof(scopes) = 'array' and scopes <@ '[\"tokens.consume\", \"entitlements.read\"]'::jsonb)
             )"
        );
        DB::statement(
            "alter table service_clients add constraint service_clients_consumer_names_a_product
             check ((prefix_role = 'consumer') = (consumes_product is not null))"
        );
    }

    /**
     * Refuses while a consumer's row exists: the role would have no meaning
     * left, and must not quietly become another one.
     */
    public function down(): void
    {
        DB::statement('alter table service_clients drop constraint service_clients_prefix_role_is_known');
        DB::statement(
            "alter table service_clients add constraint service_clients_prefix_role_is_known
             check (prefix_role in ('owner', 'reader'))"
        );
        DB::statement('alter table service_clients drop constraint service_clients_consumer_names_a_product');
        DB::statement('alter table service_clients drop constraint service_clients_consumer_scopes_are_closed');
        $this->readerScopes("prefix_role = 'owner'");
        DB::statement('alter table service_clients drop column consumes_product');
    }

    /** The reader's own rule, unchanged; only who it does not speak about moves. */
    private function readerScopes(string $others): void
    {
        DB::statement('alter table service_clients drop constraint service_clients_reader_scopes_are_read_only');
        DB::statement(
            "alter table service_clients add constraint service_clients_reader_scopes_are_read_only
             check (
                 {$others}
                 or (
                     jsonb_typeof(scopes) = 'array'
                     and not jsonb_path_exists(scopes, '\$[*] ? (@.type() != \"string\" || !(@ like_regex \"[.]read\$\"))')
                 )
             )"
        );
    }
};
