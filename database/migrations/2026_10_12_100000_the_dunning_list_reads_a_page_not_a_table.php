<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The index the admin dunning list pages on — `(tenant_id, created_at, id)`.
 *
 * The same shape and the same build as the subscription list's
 * (`2026_10_08_100000_the_subscription_list_reads_a_page_not_a_table`), which
 * carries the full reasoning: tenant first because row level security adds
 * that predicate to every query; the id because `created_at` alone ties.
 * The existing `(tenant_id, state)` and `(tenant_id, next_attempt_at)` indexes stop before the ordering columns.
 */
return new class extends Migration
{
    /**
     * CONCURRENTLY, outside a transaction, so writes to `dunning_processes` are not
     * blocked while it builds — every dunning run writes here. An INVALID
     * leftover from a failed build is dropped first, because `if not exists`
     * checks only the name and would otherwise record a silent
     * half-success (the subscription migration's docblock tells that story).
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $invalid = DB::selectOne(
            "select 1 as found from pg_index
              where indexrelid = to_regclass('dunning_processes_tenant_paging_index')
                and not indisvalid"
        );

        if ($invalid !== null) {
            DB::statement('drop index concurrently if exists dunning_processes_tenant_paging_index');
        }

        DB::statement(
            'create index concurrently if not exists dunning_processes_tenant_paging_index
                on dunning_processes (tenant_id, created_at, id)'
        );
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists dunning_processes_tenant_paging_index');
    }
};
