<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The reason a subscription changed, split from whatever a person wanted to
 * add about it (owner decision, 2026-09-13).
 *
 * `subscription_events.reason` is free text today, and it is append-only by
 * grant and kept alongside records with an eight-year fiscal retention. That
 * makes it an open channel for personal data into a table with no deletion
 * path — a support agent types a customer's name into it once and it is there
 * for the duration.
 *
 * So: a coded reason, which is what the trail is actually asked for later,
 * and a separate note with its own retention. Deleting the note on request
 * leaves the history intact, which is the point of having two columns rather
 * than one careful habit.
 *
 * Two things stated rather than hidden. The backfill, the NOT NULL and the
 * CHECK are in one migration, against the repo's own expand → backfill in a
 * job → constrain rule; it runs on zero rows today, and `subscription_events`
 * is a table that only ever grows, so the next column added here should not
 * copy this. And `down()` is structurally sound but not always reversible
 * with data: it cannot un-split a note that has been written separately from
 * its reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_events', function (Blueprint $table): void {
            $table->string('reason_code', 30)->nullable();
            $table->string('note', 200)->nullable();
        });

        // Everything written so far was the system describing itself: the
        // sweeps, the transitions, the run. Backfilled as such rather than
        // guessed at.
        DB::statement("update subscription_events set reason_code = 'system' where reason_code is null");

        DB::statement('alter table subscription_events alter column reason_code set not null');

        DB::statement(
            "alter table subscription_events add constraint subscription_events_reason_known
             check (reason_code in (
                 'upgrade', 'downgrade', 'quantity_change', 'customer_request',
                 'correction', 'migration', 'system'
             ))"
        );

        DB::statement('create index subscription_events_reason on subscription_events (tenant_id, reason_code)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists subscription_events_reason');
        DB::statement('alter table subscription_events drop constraint if exists subscription_events_reason_known');

        Schema::table('subscription_events', function (Blueprint $table): void {
            $table->dropColumn(['reason_code', 'note']);
        });
    }
};
