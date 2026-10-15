<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A voided usage record's reason by reference (HUMAN-QUEUE #108 (b)).
 *
 * The free text sat on the record with no retention window and survived a
 * forget. It now lives in `reasons` — pruned on that table's retention and
 * covered by the forget — and the record keeps the reference. The CHECK that
 * a void has a reason accepts either; the column grant follows.
 *
 * Expand only: the old text column stays, no longer written (BACKLOG).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_records', function (Blueprint $table): void {
            $table->uuid('void_reason_ref')->nullable();
        });

        DB::transaction(function (): void {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement('alter table usage_records drop constraint usage_records_void_has_a_reason');
            DB::statement('alter table usage_records add constraint usage_records_void_has_a_reason
                check ((voided_at is null) = (void_reason is null and void_reason_ref is null))');
            DB::statement('grant update (void_reason_ref) on usage_records to '.$this->role());
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement('revoke update (void_reason_ref) on usage_records from '.$this->role());
            DB::statement('alter table usage_records drop constraint usage_records_void_has_a_reason');
            DB::statement('alter table usage_records add constraint usage_records_void_has_a_reason
                check ((voided_at is null and void_reason is null) or (voided_at is not null and void_reason is not null))');
        });

        Schema::table('usage_records', function (Blueprint $table): void {
            $table->dropColumn('void_reason_ref');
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
