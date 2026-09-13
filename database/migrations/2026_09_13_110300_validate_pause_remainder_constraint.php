<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Validates the remainder bound, outside a transaction.
 *
 * Same shape as the pause constraints' VALIDATE: separated so it runs under
 * SHARE UPDATE EXCLUSIVE rather than holding the ADD CONSTRAINT's ACCESS
 * EXCLUSIVE lock through a full scan of the table every request touches.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table subscriptions validate constraint subscriptions_pause_remainder_bounded');
    }

    public function down(): void
    {
        // Nothing to undo: a constraint cannot be un-validated, and it belongs
        // to the migration that added it.
    }
};
