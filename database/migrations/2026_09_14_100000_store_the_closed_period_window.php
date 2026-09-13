<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where the period that just closed began.
 *
 * The closing window used to be derived: take the current period and walk one
 * interval back from the anchor. That is only true while every period is the
 * same length. A pause stretches one (M1.6), and a trial ending re-anchors
 * onto its own end — after either, the derived window is one the subscription
 * never had, and proration measures a real amount against a made-up length.
 *
 * Measured before this column existed: a real closed window of 2026-02-28 →
 * 2026-04-30 (61 days) derived as 2026-03-31 → 2026-04-30 (30 days). The same
 * recorded change read back as 11 366 HUF where the document carried 5 590.
 *
 * The billing run was never affected — it works from the stored columns — so
 * the invoice was right and the answer the customer saw was wrong, which is
 * the worse way round.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestampTz('previous_period_start')->nullable();
        });

        // No backfill from the anchor: deriving it is exactly the thing this
        // column replaces, and a derived value written into a stored column is
        // a fiction nobody can spot afterwards. Null means "no period has
        // closed yet that we know of", which every existing row is entitled to
        // say, and which the planner already handles.
        DB::statement(
            'alter table subscriptions add constraint subscriptions_previous_period_ordered
             check (previous_period_start is null or previous_period_start < current_period_start) not valid'
        );
    }

    public function down(): void
    {
        DB::statement('alter table subscriptions drop constraint if exists subscriptions_previous_period_ordered');

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('previous_period_start');
        });
    }
};
