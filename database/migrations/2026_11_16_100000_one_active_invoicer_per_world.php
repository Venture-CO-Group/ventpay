<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One active invoicer per tenant PER WORLD (ADR 0004 §11, A3): the test world
 * issues on the Számlázz.hu test account while the live world issues on the
 * live one, and each needs its own active row. Every existing row is a test
 * row (U2a), so the narrower index admits exactly what the old one did.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // A build that died halfway leaves an INVALID index that `if not
        // exists` would skip; the old one must not go until the new one holds.
        if ($this->exists('invoicer_accounts_one_active_per_world') && ! $this->valid('invoicer_accounts_one_active_per_world')) {
            DB::statement('drop index concurrently if exists invoicer_accounts_one_active_per_world');
        }

        DB::statement('create unique index concurrently if not exists invoicer_accounts_one_active_per_world on invoicer_accounts (tenant_id, livemode) where active');

        if (! $this->valid('invoicer_accounts_one_active_per_world')) {
            throw new RuntimeException('invoicer_accounts_one_active_per_world was built INVALID; the old index is kept.');
        }

        DB::statement('drop index concurrently if exists invoicer_accounts_one_active');
    }

    public function down(): void
    {
        // Two active rows (one per world) would make this fail loudly, which
        // is right: the old index cannot describe them.
        DB::statement('create unique index concurrently if not exists invoicer_accounts_one_active on invoicer_accounts (tenant_id) where active');
        DB::statement('drop index concurrently if exists invoicer_accounts_one_active_per_world');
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
