<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A schedule that cannot be applied has to stop trying.
 *
 * The sweep catches a failing item, logs the exception class and moves on —
 * and because the transaction rolled back, the schedule's claim came back
 * with it. The next sweep picks the same row, fails the same way, and writes
 * the same line to a log nobody reads. An hourly retry for ever is not a
 * retry, it is a silence.
 *
 * The count lives on the row so the give-up decision survives a restart, and
 * so an operator can answer "which changes never went through" with a query
 * rather than by grepping.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_schedules', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('last_attempt_at')->nullable();
            $table->string('last_error', 120)->nullable();
        });

        // Partial, because the sweep only ever reads pending rows and this is
        // the predicate it reads them by.
        DB::statement(
            'create index subscription_schedules_pending_attempts
             on subscription_schedules (effective_at, attempts)
             where applied_at is null and revoked_at is null'
        );
    }

    public function down(): void
    {
        DB::statement('drop index if exists subscription_schedules_pending_attempts');

        Schema::table('subscription_schedules', function (Blueprint $table): void {
            $table->dropColumn(['attempts', 'last_attempt_at', 'last_error']);
        });
    }
};
