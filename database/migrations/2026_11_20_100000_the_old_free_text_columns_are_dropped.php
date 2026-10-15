<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The two old free-text columns, emptied and dropped (HUMAN-QUEUE #108,
 * DESTRUCTIVE — owner approval 2026-10-15).
 *
 * `gateway_accounts.new_charges_stopped_reason` and `usage_records.void_reason`
 * have not been written since v1.10.0 (their reasons live in `reasons`, by
 * reference). v1.12.0 is the first release that names neither — v1.11.0 still
 * selected the stop reason on the connectors screen — and it must be the one
 * serving when this runs (blue/green migrates under the previous release).
 *
 * Each table's "has a reason" CHECK named the text column, so it is rewritten
 * to the reference alone: a stop (or a void) has a reference, a running
 * account (or a live record) has none. NOT VALID, on purpose: a stop or void
 * recorded before the reference existed loses its text here — what "emptied"
 * means, and what was approved — and has no reference to show for it. The
 * rule binds every row written from now on, including such a row's resume;
 * the old rows are left as they are, and nothing scans the table under an
 * exclusive lock while v1.12.0 is metering.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '5s'");

            DB::statement('alter table gateway_accounts drop constraint gateway_accounts_stop_has_a_reason');
            DB::statement('alter table gateway_accounts drop column new_charges_stopped_reason');
            DB::statement('alter table gateway_accounts add constraint gateway_accounts_stop_has_a_reason
                check ((new_charges_stopped_at is null) = (new_charges_stopped_reason_ref is null)) not valid');

            DB::statement('alter table usage_records drop constraint usage_records_void_has_a_reason');
            DB::statement('alter table usage_records drop column void_reason');
            DB::statement('alter table usage_records add constraint usage_records_void_has_a_reason
                check ((voided_at is null) = (void_reason_ref is null)) not valid');
        });
    }

    public function down(): void
    {
        // The columns come back empty — the text is gone, by design — with the
        // column grant the drop took and the earlier rule, NOT VALID for the
        // same reason as above. Rolling back past 2026_11_19 is another matter:
        // its own down() restores the text-only rule, which a stop or void
        // whose text was dropped here can no longer satisfy.
        DB::transaction(function (): void {
            Schema::table('gateway_accounts', function (Blueprint $table): void {
                $table->string('new_charges_stopped_reason', 500)->nullable();
            });

            Schema::table('usage_records', function (Blueprint $table): void {
                $table->string('void_reason', 190)->nullable();
            });

            DB::statement('grant update (void_reason) on usage_records to '.$this->role());

            DB::statement('alter table gateway_accounts drop constraint gateway_accounts_stop_has_a_reason');
            DB::statement('alter table gateway_accounts add constraint gateway_accounts_stop_has_a_reason
                check ((new_charges_stopped_at is null) = (new_charges_stopped_reason is null and new_charges_stopped_reason_ref is null)) not valid');

            DB::statement('alter table usage_records drop constraint usage_records_void_has_a_reason');
            DB::statement('alter table usage_records add constraint usage_records_void_has_a_reason
                check ((voided_at is null) = (void_reason is null and void_reason_ref is null)) not valid');
        });
    }

    private function role(): string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a role name.");
        }

        return $role;
    }
};
