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

        // Expand → backfill → constraint, and the backfill runs even though
        // no `paused` row can exist yet on any deployment we know of: a
        // migration that assumes the table is empty is a migration that fails
        // on the one database that matters. `updated_at` is when the pause was
        // written, and `active` is where a pause taken before this column
        // existed came from — there was no other route into `paused`.
        DB::table('subscriptions')
            ->where('state', 'paused')
            ->whereNull('paused_at')
            ->update(['paused_at' => DB::raw('updated_at'), 'paused_from' => 'active']);

        // A subscription is paused if and only if it knows when, and where
        // from. The two coming apart is how a resume silently extends a period
        // by nothing, or by everything.
        //
        // NOT VALID here, VALIDATE in the next migration. Adding a validating
        // CHECK takes ACCESS EXCLUSIVE for a full table scan, and
        // `subscriptions` is the table every request touches. VALIDATE takes
        // only SHARE UPDATE EXCLUSIVE — but only if it runs outside this
        // transaction: Laravel wraps a Postgres migration in one, so a
        // VALIDATE here would hold the ADD CONSTRAINT's ACCESS EXCLUSIVE lock
        // until commit and the split would buy nothing.
        DB::statement(
            "alter table subscriptions add constraint subscriptions_paused_consistently
             check ((state = 'paused') = (paused_at is not null)
                and (state = 'paused') = (paused_from is not null)) not valid"
        );

        // The states a pause can be taken from, which is the state machine's
        // own list — a contract test holds the two together. A typo puts a
        // subscription in a state it can never leave: every route back out
        // compares against `paused_from`, and a value that matches nothing
        // matches nothing for ever.
        $states = ['trialing', 'active'];

        DB::statement(
            "alter table subscriptions add constraint subscriptions_paused_from_known
             check (paused_from is null or paused_from in ('".implode("', '", $states)."')) not valid"
        );

    }

    public function down(): void
    {
        DB::statement('alter table subscriptions drop constraint if exists subscriptions_paused_from_known');
        DB::statement('alter table subscriptions drop constraint if exists subscriptions_paused_consistently');

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['paused_at', 'paused_from']);
        });
    }
};
