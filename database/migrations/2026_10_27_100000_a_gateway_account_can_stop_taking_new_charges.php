<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A gateway account that takes no NEW money (HUMAN-QUEUE #71 b, owner decision
 * of 2026-09-28).
 *
 * Switched off, it starts no charge and stores no card; what is already in
 * flight — a settlement, a refund, a dispute — carries on, because stopping
 * those would strand money that has already moved. The moment and the reason
 * are on the row; who did it and why is in the audit line beside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gateway_accounts', function (Blueprint $table): void {
            $table->timestampTz('new_charges_stopped_at')->nullable();
            $table->string('new_charges_stopped_reason', 500)->nullable();
        });

        DB::statement(
            'alter table gateway_accounts add constraint gateway_accounts_stop_has_a_reason
             check ((new_charges_stopped_at is null) = (new_charges_stopped_reason is null))'
        );
    }

    public function down(): void
    {
        DB::statement('alter table gateway_accounts drop constraint gateway_accounts_stop_has_a_reason');

        Schema::table('gateway_accounts', function (Blueprint $table): void {
            $table->dropColumn(['new_charges_stopped_at', 'new_charges_stopped_reason']);
        });
    }
};
