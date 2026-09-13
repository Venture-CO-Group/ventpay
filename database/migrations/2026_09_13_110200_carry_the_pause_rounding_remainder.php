<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The seconds a pause was short of a whole day.
 *
 * A pause extends the period by whole days, floored, because counting the
 * calendar days it crossed made a two-minute pause over midnight worth a day —
 * and nothing limits how often a subscription may pause. Flooring closes that,
 * but it opens the mirror of it: thirty pauses of one day twenty-three hours
 * is sixty days away and thirty days back, and the difference is the
 * customer's.
 *
 * So the remainder is kept and added to the next pause. It cannot be farmed —
 * it never returns more than the customer actually lost — and it makes the
 * rounding exact over a subscription's life rather than only over one pause.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->integer('pause_remainder_seconds')->default(0);
        });

        // NOT VALID here, VALIDATE in the next migration, for the same reason
        // the pause constraints are split: a validating CHECK holds ACCESS
        // EXCLUSIVE on `subscriptions` through a full table scan, and Laravel
        // wraps a Postgres migration in a transaction, so the lock would be
        // held until commit.
        DB::statement(
            'alter table subscriptions add constraint subscriptions_pause_remainder_bounded
             check (pause_remainder_seconds >= 0 and pause_remainder_seconds < 86400) not valid'
        );
    }

    public function down(): void
    {
        DB::statement('alter table subscriptions drop constraint if exists subscriptions_pause_remainder_bounded');

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('pause_remainder_seconds');
        });
    }
};
