<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The wizard's three additions to `service_clients` (ADR 0003 §2 / §3):
 *
 * - `customer_ref_prefix` — the ONE app-prefix this client may write into
 *   `customers.external_ref` (`DatabaseCustomers::create()`'s prefix guard).
 *   The same shape as `webhook_endpoints.customer_ref_prefix`
 *   (`^[a-z][a-z0-9-]*$`, `\z` at the database too — see
 *   `DatabaseWebhookEndpoints`'s own comment on why `$` alone is not safe),
 *   and a partial unique index: two clients of the same tenant cannot claim
 *   the same prefix, but any number of clients may carry none.
 * - `plan_allow_list` — which published plan KEYS this client may sell or
 *   read (`PlanAllowList`); `null` is every plan, the existing behaviour.
 * - `credential_status` — `pending_ventsso` until an owner attests it
 *   (`ServiceClients::attestCredential()`).
 *
 * Nullable/defaulted throughout, and the rows that predate this migration are
 * backfilled to `active`: they were already authenticating before the wizard
 * existed, by whatever means stood in for ventSSO at the time, and a
 * migration that left them `pending_ventsso` would make a live integration
 * look unfinished.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_clients', function (Blueprint $table): void {
            $table->string('customer_ref_prefix', 50)->nullable();
            $table->jsonb('plan_allow_list')->nullable();
            $table->string('credential_status')->default('pending_ventsso');
        });

        DB::table('service_clients')->update(['credential_status' => 'active']);

        DB::statement(
            "alter table service_clients add constraint service_clients_credential_status_is_known
             check (credential_status in ('pending_ventsso', 'active'))"
        );

        // `$`, not `\z`: Postgres's own `~` operator has no multiline
        // behaviour to opt out of — unlike PCRE, `$` here matches only the
        // true end of the string — so there is nothing for `\z` to fix.
        // Mirrors `a_webhook_endpoint_can_filter_by_customer_ref_prefix`.
        DB::statement(
            "alter table service_clients add constraint service_clients_customer_ref_prefix_is_a_slug
             check (customer_ref_prefix is null or customer_ref_prefix ~ '^[a-z][a-z0-9-]*$')"
        );

        DB::statement(
            'create unique index service_clients_tenant_customer_ref_prefix_unique
             on service_clients (tenant_id, customer_ref_prefix) where customer_ref_prefix is not null'
        );
    }

    public function down(): void
    {
        Schema::table('service_clients', function (Blueprint $table): void {
            $table->dropColumn(['customer_ref_prefix', 'plan_allow_list', 'credential_status']);
        });
    }
};
