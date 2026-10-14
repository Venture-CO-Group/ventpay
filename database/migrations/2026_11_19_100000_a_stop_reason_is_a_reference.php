<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A gateway account's stop reason by reference (HUMAN-QUEUE #108 (a)).
 *
 * The free text sat on the account row for as long as the stop lasted —
 * years, possibly — with no retention of its own. It now lives in `reasons`,
 * pruned on that table's retention, and the row keeps only the reference.
 *
 * Expand only: the old text column stays, no longer written; dropping it is a
 * destructive step for its own, approved migration (BACKLOG).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gateway_accounts', function (Blueprint $table): void {
            $table->uuid('new_charges_stopped_reason_ref')->nullable();
        });

        // A stop still has a reason — now either the old text or the
        // reference — and a running account has neither.
        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement('alter table gateway_accounts drop constraint gateway_accounts_stop_has_a_reason');
            DB::statement('alter table gateway_accounts add constraint gateway_accounts_stop_has_a_reason
                check ((new_charges_stopped_at is null) = (new_charges_stopped_reason is null and new_charges_stopped_reason_ref is null))');
        });
    }

    public function down(): void
    {
        // Back to the text rule: refused by the database if any stop is held
        // only by reference — which is right, the old rule cannot describe it.
        DB::transaction(function (): void {
            DB::statement('alter table gateway_accounts drop constraint gateway_accounts_stop_has_a_reason');
            DB::statement('alter table gateway_accounts add constraint gateway_accounts_stop_has_a_reason
                check ((new_charges_stopped_at is null) = (new_charges_stopped_reason is null))');
        });

        Schema::table('gateway_accounts', function (Blueprint $table): void {
            $table->dropColumn('new_charges_stopped_reason_ref');
        });
    }
};
