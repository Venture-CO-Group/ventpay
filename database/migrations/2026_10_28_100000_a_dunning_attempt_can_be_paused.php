<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A dunning attempt the owner's switch held back (HUMAN-QUEUE #71 b): the
 * gateway account takes no new charges, so no card was asked and no rung is
 * spent. Its own outcome, not a deferral — a deferral is our side breaking,
 * and has a cap that would end the chase.
 *
 * The rollback narrows the check NOT VALID, as the `conflicted` one does: the
 * table is append-only, and an attempt that was paused stays in the history.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table dunning_attempts drop constraint dunning_attempts_outcome_allowed');

        DB::statement(
            "alter table dunning_attempts add constraint dunning_attempts_outcome_allowed
             check (outcome in ('succeeded', 'failed', 'skipped', 'deferred', 'conflicted', 'paused'))"
        );
    }

    public function down(): void
    {
        DB::statement('alter table dunning_attempts drop constraint dunning_attempts_outcome_allowed');

        DB::statement(
            "alter table dunning_attempts add constraint dunning_attempts_outcome_allowed
             check (outcome in ('succeeded', 'failed', 'skipped', 'deferred', 'conflicted')) not valid"
        );
    }
};
