<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An order for the audit trail.
 *
 * `created_at` is stored to the microsecond, but a request that writes several
 * rows inside one transaction writes them all at the same clock reading —
 * Laravel's `now()` is frozen for the request, and tests freeze it outright.
 * Ordering by it then returns whatever Postgres finds convenient, so "the plan
 * was created, then a version was drafted" and its reverse are equally likely
 * answers to the same question.
 *
 * For an append-only trail that exists to say what happened in what order,
 * that is the one thing it must not be vague about. A sequence is monotonic by
 * construction and costs a bigint.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create sequence audit_logs_sequence_seq as bigint');
        DB::statement('alter table audit_logs add column sequence bigint');
        DB::statement(
            "alter table audit_logs alter column sequence set default nextval('audit_logs_sequence_seq')"
        );
        DB::statement("update audit_logs set sequence = nextval('audit_logs_sequence_seq') where sequence is null");
        DB::statement('alter table audit_logs alter column sequence set not null');
        DB::statement('alter sequence audit_logs_sequence_seq owned by audit_logs.sequence');
        DB::statement('alter table audit_logs add constraint audit_logs_sequence_unique unique (sequence)');

        // Usage only: the application inserts, and the sequence is how the
        // row gets its number. No update or delete privilege exists on the
        // table, and none is added here.
        DB::statement('grant usage, select on sequence audit_logs_sequence_seq to '.$this->appRole());

        DB::statement('create index audit_logs_tenant_sequence on audit_logs (tenant_id, sequence)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists audit_logs_tenant_sequence');
        DB::statement('alter table audit_logs drop constraint if exists audit_logs_sequence_unique');
        DB::statement('alter table audit_logs drop column if exists sequence');
        DB::statement('drop sequence if exists audit_logs_sequence_seq');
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
