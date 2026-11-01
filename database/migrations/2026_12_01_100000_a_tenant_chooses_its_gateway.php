<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Which gateway a tenant charges through, per world (owner decision,
 * 2026-11-01; specifikáció 2.4 — several gateways active at once).
 *
 * Until now the answer was the deployment's `PAYMENTS_DRIVER` for every tenant.
 * It stays the answer for every tenant that has not chosen: a tenant with no
 * active account charges through the configured driver, so this migration
 * changes nothing for anybody until an owner activates an account
 * (`ventpay:activate-gateway`, or the connectors screen).
 *
 * The same shape as the invoicer accounts' `active` (A3): a boolean, and at
 * most one active row per tenant and world, held by a partial unique index
 * rather than by the code that writes it. Expand-only: a nullable-free boolean
 * with a default is a metadata change in PostgreSQL 17, no table rewrite.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table gateway_accounts add column if not exists active boolean not null default false');

        if ($this->exists('gateway_accounts_one_active_per_world') && ! $this->valid('gateway_accounts_one_active_per_world')) {
            DB::statement('drop index concurrently if exists gateway_accounts_one_active_per_world');
        }

        DB::statement('create unique index concurrently if not exists gateway_accounts_one_active_per_world on gateway_accounts (tenant_id, livemode) where active');

        if (! $this->valid('gateway_accounts_one_active_per_world')) {
            throw new RuntimeException('gateway_accounts_one_active_per_world was built INVALID.');
        }
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists gateway_accounts_one_active_per_world');
        DB::statement('alter table gateway_accounts drop column if exists active');
    }

    private function exists(string $index): bool
    {
        return DB::selectOne('select 1 as x from pg_class where relname = ?', [$index]) !== null;
    }

    private function valid(string $index): bool
    {
        return (bool) (DB::selectOne(
            'select ix.indisvalid as v from pg_index ix join pg_class i on i.oid = ix.indexrelid where i.relname = ?',
            [$index],
        )->v ?? false);
    }
};
