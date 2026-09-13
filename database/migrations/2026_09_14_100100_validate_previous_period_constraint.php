<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Validates the previous-period ordering, outside a transaction.
 *
 * Same split as the pause constraints: a validating CHECK holds ACCESS
 * EXCLUSIVE on `subscriptions` through a full table scan, and Laravel wraps a
 * Postgres migration in a transaction, so it has to run on its own.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table subscriptions validate constraint subscriptions_previous_period_ordered');
    }

    public function down(): void
    {
        // A constraint cannot be un-validated.
    }
};
