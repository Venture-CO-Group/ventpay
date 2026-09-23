<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The index the admin subscription list pages on.
 *
 * `DatabaseSubscriptionBrowse` orders by `(created_at, id)` and asks for rows
 * after the cursor. Its own docblock says "the index has to carry both or
 * this reads the whole table to find the page" — AND NO SUCH INDEX EXISTED.
 * `explain` showed a Sort over every one of the tenant's subscriptions for
 * each page, so the cost of page two was the cost of the whole base, and the
 * shape of the failure is that it only shows up on the tenants who have
 * enough subscriptions to make a list screen worth opening.
 *
 * TENANT FIRST, because row level security adds `tenant_id = …` to every
 * query on this table and a leading `created_at` would make the index useless
 * for the one predicate that is always there.
 *
 * The two existing indexes do not cover this: `(tenant_id, state)` stops
 * before the ordering columns, and `(tenant_id, current_period_end)` orders
 * by a different date entirely.
 */
return new class extends Migration
{
    /**
     * CONCURRENTLY, and therefore outside a transaction.
     *
     * A plain `create index` holds a lock that blocks writes to
     * `subscriptions` for as long as the build takes — and the billing run,
     * the dunning worker and every webhook-triggered state change write that
     * table. On a small tenant that is milliseconds; on the tenant whose list
     * this index exists for, it is the window in which renewals queue up.
     * `concurrently` cannot run inside a transaction block, hence this flag.
     *
     * `if not exists` / `if exists`, because a concurrent build that fails
     * halfway leaves an INVALID index behind, and a re-run must be able to
     * step over the name rather than fail on it. (An invalid leftover is
     * dropped by `down()` and rebuilt by the next `up()`.)
     */
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(
            'create index concurrently if not exists subscriptions_tenant_paging_index
                on subscriptions (tenant_id, created_at, id)'
        );
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists subscriptions_tenant_paging_index');
    }
};
