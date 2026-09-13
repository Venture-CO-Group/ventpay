<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the current pause began (owner decision, 2026-09-13).
 *
 * Pausing stops the period's clock: the period extends by however long the
 * subscription was away, so a customer pays for a month and gets a month.
 * That is what removes the hard question from the problem — nobody has to
 * know which days were served, because every day paid for is a day given.
 *
 * The moment is on the row rather than derived from the event history at
 * resume time. The history has it, but the resume is a write that has to
 * compute a new boundary, and a boundary computed from a scan of events is a
 * boundary that changes if anybody ever writes an event out of order. One
 * column, written when the pause starts and cleared when it ends, cannot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestampTz('paused_at')->nullable();
            // And what it paused *from*. Resuming has to put the subscription
            // back where it was, not into whatever state the caller guessed:
            // a trial that pauses is still a trial when it comes back, and
            // returning it as `active` would claim a paid period had begun
            // while free days were still owed — which the billable-period
            // constraint refuses outright.
            $table->string('paused_from', 20)->nullable();
        });

        // A subscription is paused if and only if it knows when. The two
        // coming apart is how a resume silently extends a period by nothing,
        // or by everything.
        DB::statement(
            "alter table subscriptions add constraint subscriptions_paused_consistently
             check ((state = 'paused') = (paused_at is not null)
                and (state = 'paused') = (paused_from is not null))"
        );
    }

    public function down(): void
    {
        DB::statement('alter table subscriptions drop constraint if exists subscriptions_paused_consistently');

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['paused_at', 'paused_from']);
        });
    }
};
