<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An order for the subscription's history.
 *
 * The same gap the phases had and the audit log had: several transitions
 * inside one request share a clock reading, because `now()` is frozen for the
 * request. Ordering by the timestamp then leaves the tie to a random uuid,
 * and "which state was it in last" is exactly what the billing run asks
 * before deciding whether a cancelled subscription owes for the month it just
 * served. A wrong answer there bills a free trial.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create sequence subscription_events_sequence_seq as bigint');
        DB::statement('alter table subscription_events add column sequence bigint');
        DB::statement(
            "alter table subscription_events
             alter column sequence set default nextval('subscription_events_sequence_seq')"
        );
        DB::statement(
            "update subscription_events set sequence = nextval('subscription_events_sequence_seq')
             where sequence is null"
        );
        DB::statement('alter table subscription_events alter column sequence set not null');
        DB::statement(
            'alter sequence subscription_events_sequence_seq owned by subscription_events.sequence'
        );
        DB::statement(
            'alter table subscription_events add constraint subscription_events_sequence_unique unique (sequence)'
        );

        DB::statement('grant usage, select on sequence subscription_events_sequence_seq to '.$this->appRole());

        DB::statement(
            'create index subscription_events_history
             on subscription_events (subscription_id, created_at, sequence)'
        );
    }

    public function down(): void
    {
        DB::statement('drop index if exists subscription_events_history');
        DB::statement(
            'alter table subscription_events drop constraint if exists subscription_events_sequence_unique'
        );
        DB::statement('alter table subscription_events drop column if exists sequence');
        DB::statement('drop sequence if exists subscription_events_sequence_seq');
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
