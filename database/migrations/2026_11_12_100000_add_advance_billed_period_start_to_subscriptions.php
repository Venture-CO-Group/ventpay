<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which period's fee has been billed in advance (owner decision, 2026-10-13,
 * HUMAN-QUEUE #119 (a)).
 *
 * With `ventpay.billing.timing = advance` the fee is billed when the period
 * starts. `billed_through` cannot carry that: it is the frontier the period
 * END measures against, and setting it at the start would stop the run from
 * ever rolling the period. This is the second, independent mark — the start
 * of the period whose fee has been raised — so the hourly selection stops
 * picking the same running period up again.
 *
 * Here rather than read from `billing_documents` for the same reason as
 * `billed_through`: selection is the Subscriptions module's question.
 *
 * Expand-only: a nullable column, nothing backfilled. Null means "not billed
 * in advance", which is true of every row today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestampTz('advance_billed_period_start')->nullable();
        });

        // The selection reads active rows by their running period; without it
        // the hourly pass scans every subscription the tenant ever had.
        DB::statement(
            'create index subscriptions_advance_frontier
             on subscriptions (tenant_id, state, current_period_start)'
        );
    }

    public function down(): void
    {
        DB::statement('drop index if exists subscriptions_advance_frontier');

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('advance_billed_period_start');
        });
    }
};
