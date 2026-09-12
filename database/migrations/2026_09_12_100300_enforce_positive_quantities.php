<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A subscription to nothing.
 *
 * `quantity` is an unsigned bigint on the item, the schedule and the phase,
 * which stops it going
 * negative and says nothing about zero. Zero multiplies every amount to
 * nothing: a phase with no seats bills nothing and credits nothing, and the
 * customer holds no licences while the subscription reads as active. The
 * application refuses it now; this is what makes a migration, a console
 * script or the next writer unable to.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['subscription_items', 'subscription_schedules', 'subscription_phases'] as $table) {
            DB::statement(
                "alter table {$table} add constraint {$table}_quantity_positive check (quantity >= 1)"
            );
        }
    }

    public function down(): void
    {
        foreach (['subscription_items', 'subscription_schedules', 'subscription_phases'] as $table) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_quantity_positive");
        }
    }
};
