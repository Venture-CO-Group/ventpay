<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the maintenance commands removed, and on whose authority.
 *
 * Thinning an append-only table is exactly the operation that has to leave a
 * record: a run with the wrong retention window must not be able to leave
 * nothing behind saying how much went.
 *
 * `audit_logs` cannot be that record and the reason is structural, not
 * convenience. Every audit row belongs to a tenant, under row level security,
 * and it is deleted with that tenant. A maintenance run belongs to none —
 * `gateway_events` has no tenant column at all — so a row written there would
 * either be unreadable or would claim something that did not happen per
 * tenant. An application log is not the answer either: the specification gives
 * the audit eight years and says nothing about the log, so the trail of
 * thinning an eight-year table would live ninety days, and a log line is not
 * append-only against anybody.
 *
 * So the trail gets the same shape as the thing it describes: no tenant,
 * insert and read and nothing else, and no foreign key pointing at it — the
 * removal guard on `gateway_events` exists because a cascade would otherwise
 * reach it, and here there is nothing to cascade from.
 *
 * One row per batch rather than one per run, so a run that dies half way still
 * accounts for what it had already removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('command', 100);
            // What the run was acting on, so a reader knows which table got
            // thinner without having to know what the command does.
            $table->string('target', 64);
            $table->unsignedInteger('affected');
            // The window the run applied, as it applied it. Reconstructing it
            // later from config is reconstructing what the config says now.
            $table->timestampTz('cutoff')->nullable();
            $table->string('actor_type', 32);
            $table->string('actor_id', 128)->nullable();
            // The options the run was given, so "why did this delete so much"
            // has an answer.
            // jsonb, not text: the admin screens will want to ask which runs
            // used which retention window, and a string column answers that
            // with a LIKE.
            $table->jsonb('options');
            $table->timestampTz('ran_at');

            $table->index(['target', 'ran_at']);
        });

        // The audit log's pattern, for the same threat and at the same price.
        // A grant keeps the application role out, but the owner both deletes
        // the events and could delete the record of deleting them. A monotonic
        // unique sequence does not prevent that — it makes it visible, because
        // a removed row leaves a hole nobody can fill in afterwards.
        DB::statement('create sequence maintenance_runs_sequence_seq as bigint');
        DB::statement(
            "alter table maintenance_runs add column sequence bigint not null
             default nextval('maintenance_runs_sequence_seq')"
        );
        DB::statement('alter sequence maintenance_runs_sequence_seq owned by maintenance_runs.sequence');
        DB::statement('alter table maintenance_runs add constraint maintenance_runs_sequence_unique unique (sequence)');

        $role = (string) Config::get('ventpay.tenancy.app_role');

        // Read and insert, nothing else. The admin screens will read it; the
        // commands write it; nobody edits it.
        DB::statement("grant select, insert on maintenance_runs to {$role}");
        // Usage only: the application inserts, and the sequence is how the
        // insert gets its number.
        DB::statement("grant usage, select on sequence maintenance_runs_sequence_seq to {$role}");
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_runs');
        DB::statement('drop sequence if exists maintenance_runs_sequence_seq');
    }
};
