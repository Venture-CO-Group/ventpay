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
 * Stated as the states that are invoiced, not as a list of exemptions. The
 * first version listed the states to let through, and left out `paused` — so
 * `trialing → paused`, which the state machine allows and nothing else
 * forbids, became a guaranteed 500 on every trial. A rule written as a
 * denial has to anticipate every state anybody will ever add; written as the
 * two states it is actually about, it does not.
 *
 * The two are exactly `SubscriptionState::hasDocumentForPeriod()`, which is
 * where the same question is answered in PHP. Nothing else is invoiced, so
 * nothing else can be harmed by a period that overlaps a trial.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "alter table subscriptions add constraint subscriptions_billable_period_after_trial
             check (
                 trial_end is null
                 or state not in ('active', 'past_due')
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
