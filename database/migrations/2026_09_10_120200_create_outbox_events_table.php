<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Domain events, written in the same transaction as the state change.
 *
 * That is the whole point of an outbox: there is no moment where the event
 * left but the state did not, or the state changed and the event vanished. The
 * relay publishes from here, once per event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Ordering is part of an outbox's contract, and timestamps tie:
            // three events recorded in one request share a created_at to the
            // microsecond, and a uuid tiebreak is a random order.
            $table->bigIncrements('sequence')->unique();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->jsonb('payload');
            $table->uuid('trace_id')->nullable();
            $table->timestampTz('published_at')->nullable();
            // Exponential backoff per specifikáció 19.2 — 1 m, 5 m, 30 m, 2 h,
            // 6 h, 24 h — then dead letter, which an operator can replay.
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('dead_lettered_at')->nullable();
            $table->integer('attempts')->default(0);
            // The exception class and code, never the message: a QueryException
            // message carries the full SQL with its bindings, which is a
            // customer's name and tax number in a tenant-scoped table.
            $table->string('last_error_type')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestampsTz();

            // The relay reads this: due, unpublished, not dead-lettered, in
            // recorded order.
            $table->index(['published_at', 'available_at', 'sequence']);
            $table->index('dead_lettered_at');
        });

        TenantPolicy::apply('outbox_events', ['select', 'insert', 'update']);

        // Inserting into a bigserial column needs the sequence as well as the
        // table.
        $role = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a SQL identifier.");
        }

        DB::statement("grant usage, select on sequence outbox_events_sequence_seq to {$role}");
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_events');
    }
};
