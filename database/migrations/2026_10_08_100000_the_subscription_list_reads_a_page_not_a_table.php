<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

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
    public function up(): void
    {
        Schema::table('subscriptions', function ($table): void {
            $table->index(['tenant_id', 'created_at', 'id'], 'subscriptions_tenant_paging_index');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function ($table): void {
            $table->dropIndex('subscriptions_tenant_paging_index');
        });
    }
};
