<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner decision, 2026-10-01: a revoked client no longer holds its
 * `customer_ref_prefix` forever.
 *
 * Before this, `service_clients_tenant_customer_ref_prefix_unique` was
 * partial only on `customer_ref_prefix is not null` — a client abandoned
 * (wizard packet 2's `Abandon`, which revokes the `service_clients` row it
 * created) kept its prefix claimed, so a tenant could never restart the
 * wizard for the same app without choosing a new prefix, even though the
 * first attempt never went anywhere.
 *
 * `revoked_at is null` added to the predicate: once a client is revoked,
 * nothing about it blocks a later registration from reusing its prefix. The
 * `client_id` itself is NOT released by this — `DatabaseIntegrationSetups::
 * registerClient()` is what then has to avoid colliding with the revoked
 * row's own `client_id` on a restart, by trying a fresh one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('drop index if exists service_clients_tenant_customer_ref_prefix_unique');
        DB::statement(
            'create unique index service_clients_tenant_customer_ref_prefix_unique
             on service_clients (tenant_id, customer_ref_prefix)
             where customer_ref_prefix is not null and revoked_at is null'
        );
    }

    public function down(): void
    {
        DB::statement('drop index if exists service_clients_tenant_customer_ref_prefix_unique');
        DB::statement(
            'create unique index service_clients_tenant_customer_ref_prefix_unique
             on service_clients (tenant_id, customer_ref_prefix)
             where customer_ref_prefix is not null'
        );
    }
};
