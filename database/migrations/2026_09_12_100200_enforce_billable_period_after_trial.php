<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A period that gets invoiced cannot begin before the trial ended.
 *
 * The whole proration model rests on one unstated assumption: the period is
 * invoiced in full, at the plan the phase at its start was on. A period that
 * overlaps the free trial days breaks it quietly — the credit and the charge
 * get computed for days nobody was ever billed for, and the numbers still look
 * like numbers. Measured on a fourteen-day trial: 47 000 HUF invoiced where
 * 33 000 was owed.
 *
 * Three routes out of `trialing` have to re-anchor, and the application now
 * does on all of them. This is the reason a fourth one cannot be written by
 * accident — including by a migration or a console script, which is where the
 * application's own care does not reach.
 *
 * `trialing` and `incomplete` are exempt because that is exactly what their
 * period is: the one nobody is invoiced for. The terminal states are exempt
 * for the same reason from the other end — a subscription cancelled during
 * its trial keeps the period it had, and nothing will ever be raised against
 * it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "alter table subscriptions add constraint subscriptions_billable_period_after_trial
             check (
                 trial_end is null
                 or state in ('trialing', 'incomplete', 'canceled', 'incomplete_expired')
                 or current_period_start >= trial_end
             )"
        );
    }

    public function down(): void
    {
        DB::statement(
            'alter table subscriptions drop constraint if exists subscriptions_billable_period_after_trial'
        );
    }
};
