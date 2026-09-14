<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the provider resolved a dispute, as distinct from when we wrote it down.
 *
 * `resolved_at` answers "when did this system record the outcome", which is
 * what a support screen and an audit trail want. The reconciliation needs a
 * different answer: when the money moved on the provider's books, because that
 * is the clock its ledger is windowed on.
 *
 * The two are not interchangeable and the gap is not bounded — a dispute
 * reaches us only through a webhook, with a queue, retries and a replay path
 * behind it. Dated by ours, a dispute won weeks after it opened puts the money
 * coming back on the wrong day, and the provider's positive adjustment on the
 * right one: two confident false items, in two months.
 *
 * Nullable, and the read model requires it. A won dispute whose resolution
 * moment we were never told is simply not a movement yet — an obviously
 * incomplete row, which is the better of the two ways to be wrong.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disputes', function (Blueprint $table): void {
            $table->timestampTz('provider_resolved_at')->nullable()->after('resolved_at');
        });
    }

    public function down(): void
    {
        Schema::table('disputes', function (Blueprint $table): void {
            $table->dropColumn('provider_resolved_at');
        });
    }
};
