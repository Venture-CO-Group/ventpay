<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Validates the pause constraints, outside a transaction.
 *
 * `ADD CONSTRAINT … NOT VALID` takes ACCESS EXCLUSIVE on `subscriptions` and
 * holds it until its transaction commits, so validating in the same migration
 * would scan the whole table under the lock every request is waiting on.
 * Separated and with the transaction turned off, VALIDATE runs under SHARE
 * UPDATE EXCLUSIVE and lets reads and writes through.
 *
 * Idempotent by construction: validating an already-valid constraint is a
 * no-op, which is what makes a non-transactional migration safe to re-run
 * after a failure.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        foreach (['subscriptions_paused_consistently', 'subscriptions_paused_from_known'] as $constraint) {
            DB::statement("alter table subscriptions validate constraint {$constraint}");
        }
    }

    public function down(): void
    {
        // Nothing to undo: the constraints belong to the migration that added
        // them, and a constraint cannot be un-validated.
    }
};
