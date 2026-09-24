<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The index the admin payment list pages on — `(tenant_id, created_at, id)`.
 *
 * The same shape and the same build as the subscription list's
 * (`2026_10_08_100000_the_subscription_list_reads_a_page_not_a_table`), which
 * carries the full reasoning: tenant first because row level security adds
 * that predicate to every query; the id because `created_at` alone ties.
 * The existing `(tenant_id, state)` and `(tenant_id, billing_document_id)` indexes stop before the ordering columns.
 */
return new class extends Migration
{
    /**
     * CONCURRENTLY, outside a transaction, so writes to `payments` are not
     * blocked while it builds — every charge and webhook sync writes here. An INVALID
     * leftover from a failed build is dropped first, because `if not exists`
     * checks only the name and would otherwise record a silent
     * half-success (the subscription migration's docblock tells that story).
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $invalid = DB::selectOne(
            "select 1 as found from pg_index
              where indexrelid = to_regclass('payments_tenant_paging_index')
                and not indisvalid"
        );

        if ($invalid !== null) {
            DB::statement('drop index concurrently if exists payments_tenant_paging_index');
        }

        DB::statement(
            'create index concurrently if not exists payments_tenant_paging_index
                on payments (tenant_id, created_at, id)'
        );
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists payments_tenant_paging_index');
    }
};
