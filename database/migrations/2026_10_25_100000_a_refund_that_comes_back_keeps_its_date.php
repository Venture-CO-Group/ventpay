<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a refund that had gone out came back (HUMAN-QUEUE #37).
 *
 * A refund can succeed and fail afterwards — the card is closed, the
 * provider books a `refund_failure` and the money returns to our balance.
 * The refund's own `refunded_at` used to be cleared when that happened, so
 * the movement vanished from every reconciliation window while the provider's
 * ledger kept both: the refund on one day, its reversal on another. Now the
 * first date stays and the second has its own column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table): void {
            $table->timestampTz('reversed_at')->nullable();
        });

        DB::statement(
            'alter table refunds add constraint refunds_reversed_after_refunded
             check (reversed_at is null or (refunded_at is not null and state <> \'succeeded\'))'
        );
    }

    public function down(): void
    {
        DB::statement('alter table refunds drop constraint refunds_reversed_after_refunded');

        Schema::table('refunds', function (Blueprint $table): void {
            $table->dropColumn('reversed_at');
        });
    }
};
