<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two things a phase has to carry for proration to be right.
 *
 * An order. `started_at` is stored to the second, and two changes inside the
 * same second — a script, a double submit with different idempotency keys, a
 * subscription created and changed at once — get the same timestamp. Postgres
 * is then free to return them in either order, and the proration chain would
 * pair Pro with Enterprise and Enterprise with Business: the wrong plan's
 * price, silently.
 *
 * And whether the period it began in was being invoiced. The billable check
 * used to read the subscription's state at the moment somebody asked, so a
 * card failing three days after an upgrade erased the upgrade's charge as well
 * as its credit — a later, unrelated event deleting money that was already
 * earned. The answer belongs to the phase, decided when it was written.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Expand, backfill, constrain. `prorates` says whether the period the
        // phase began in was one that gets invoiced, and a blanket default of
        // true would claim exactly that about every trial phase already
        // written — inventing credits for periods nobody was charged for.
        Schema::table('subscription_phases', function (Blueprint $table): void {
            $table->boolean('prorates')->nullable();
        });

        // Only the trial is read from the subscription, because trial_end is
        // a fixed moment that the phase's own start can be compared against.
        // The state deliberately is not: a subscription cancelled today would
        // otherwise mark every phase it ever had as "never invoiced",
        // including ones written in active, invoiced periods — the very
        // pattern of a later event deleting money already earned that this
        // column exists to stop. Historical states live in
        // subscription_events; this migration runs against zero rows, and the
        // day it does not, it should read them.
        DB::statement(
            'update subscription_phases p
                set prorates = (s.trial_end is null or p.started_at >= s.trial_end)
               from subscriptions s
              where s.id = p.subscription_id
                and p.prorates is null'
        );

        DB::statement('alter table subscription_phases alter column prorates set default true');
        DB::statement('alter table subscription_phases alter column prorates set not null');

        // A named sequence rather than bigIncrements: the latter also claims
        // the primary key, which the uuid already holds.
        DB::statement('create sequence subscription_phases_ordinal_seq as bigint');
        DB::statement('alter table subscription_phases add column ordinal bigint');
        DB::statement(
            "alter table subscription_phases
             alter column ordinal set default nextval('subscription_phases_ordinal_seq')"
        );
        DB::statement('update subscription_phases set ordinal = nextval(\'subscription_phases_ordinal_seq\') where ordinal is null');
        DB::statement('alter table subscription_phases alter column ordinal set not null');
        DB::statement('alter sequence subscription_phases_ordinal_seq owned by subscription_phases.ordinal');
        DB::statement('alter table subscription_phases add constraint subscription_phases_ordinal_unique unique (ordinal)');

        DB::statement('grant usage, select on sequence subscription_phases_ordinal_seq to '.$this->appRole());

        DB::statement('create index subscription_phases_chain on subscription_phases (subscription_id, started_at, ordinal)');

        // A phase that ends before it began is not a wrong number, it is an
        // interval that cannot be reasoned about: the overlap filter drops it
        // silently, so the change it records disappears rather than being
        // visibly wrong. The application refuses to write one in two places;
        // this is the one that also covers a migration, a data fix, and
        // whatever writes the next phase-opening path.
        DB::statement(
            'alter table subscription_phases add constraint subscription_phases_interval_forward
             check (ended_at is null or ended_at >= started_at)'
        );

        // The whole `whereNull('ended_at')` logic assumes exactly one open
        // phase per subscription, and until now only the conditional UPDATEs
        // in PHP held it up. subscription_schedules has had the same partial
        // index since it was created; this is its missing pair.
        DB::statement(
            'create unique index subscription_phases_one_open
             on subscription_phases (subscription_id)
             where ended_at is null'
        );
    }

    public function down(): void
    {
        DB::statement('drop index if exists subscription_phases_one_open');
        DB::statement('alter table subscription_phases drop constraint if exists subscription_phases_interval_forward');
        DB::statement('drop index if exists subscription_phases_chain');

        Schema::table('subscription_phases', function (Blueprint $table): void {
            $table->dropColumn(['ordinal', 'prorates']);
        });

        DB::statement('drop sequence if exists subscription_phases_ordinal_seq');
    }

    private function appRole(): string
    {
        $role = (string) config('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a SQL identifier.");
        }

        return $role;
    }
};
