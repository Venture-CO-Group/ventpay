<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-role money limits for the admin's human actions, and what each person has
 * used today (UI v2 U9, ADR 0005).
 *
 *  - `role_limits`: tenant-scoped, the same in both worlds. One row per
 *    (tenant, role); `owner` is excluded by a CHECK — the owner has no amount
 *    limit, only the step-up threshold. Whole minor units, HUF only (the
 *    reference currency the MNB conversion lands in). A role with NO row has
 *    limit 0: the application reads a missing row as "may not", never as
 *    "unlimited".
 *  - `role_limit_usages`: per person and Budapest day, one world each. The
 *    row is locked `FOR UPDATE` while a reservation is checked, so two
 *    parallel refunds cannot both slip under the daily limit.
 *
 * Only tenants that EXISTED when this ran got rows (100 000 HUF per
 * transaction, daily equal to it — the strictest sensible value until the
 * owner decided; a later migration moved the daily default to 500 000,
 * HUMAN-QUEUE #128). A tenant created afterwards gets NO row, so every
 * non-owner role's limit is 0: only the owner can refund or credit until the
 * owner sets the limits on the settings page. That is deliberate and
 * fail-closed, pending an owner decision on a default for new tenants — not an
 * oversight in the provisioning.
 */
return new class extends Migration
{
    private const ROLES = ['admin', 'finance', 'support', 'readonly'];

    public function up(): void
    {
        Schema::create('role_limits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('role', 16);
            $table->bigInteger('per_transaction_limit_minor');
            $table->bigInteger('daily_limit_minor');
            $table->char('currency', 3)->default('HUF');
            // The ventSSO subject of the owner who last changed it — never an e-mail.
            $table->string('updated_by_sub', 128)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'role']);
        });

        DB::statement("alter table role_limits add constraint role_limits_role_check check (role in ('admin','finance','support','readonly'))");
        DB::statement("alter table role_limits add constraint role_limits_currency_check check (currency = 'HUF')");
        DB::statement('alter table role_limits add constraint role_limits_amounts_check check (per_transaction_limit_minor >= 0 and daily_limit_minor >= per_transaction_limit_minor)');

        TenantPolicy::apply('role_limits', ['select', 'insert', 'update']);

        Schema::create('role_limit_usages', function (Blueprint $table): void {
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('sso_sub', 128);
            $table->date('day');
            $table->bigInteger('used_minor')->default(0);
            $table->timestampsTz();

            $table->primary(['tenant_id', 'livemode', 'sso_sub', 'day']);
        });

        DB::statement('alter table role_limit_usages add constraint role_limit_usages_used_check check (used_minor >= 0)');

        TenantPolicy::apply('role_limit_usages', ['select', 'insert', 'update']);
        ModePolicy::apply('role_limit_usages');

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('role_limit_usages');
        Schema::dropIfExists('role_limits');
    }

    /**
     * The default for tenants that already exist. Row level security is FORCEd,
     * so each tenant is bound for the length of its own insert (local to the
     * transaction, as the retention trigger does).
     */
    private function backfill(): void
    {
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        if (preg_match('/^[a-z_][a-z0-9_.]*$/', $variable) !== 1) {
            throw new RuntimeException("Refusing to use '{$variable}' as a session variable.");
        }

        $roles = "'".implode("','", self::ROLES)."'";

        DB::unprepared(<<<SQL
            do \$\$
            declare t record; r text;
            begin
                for t in select id from tenants loop
                    perform set_config('{$variable}', t.id::text, true);
                    foreach r in array array[{$roles}] loop
                        insert into role_limits (id, tenant_id, role, per_transaction_limit_minor, daily_limit_minor, currency, created_at, updated_at)
                        values (gen_random_uuid(), t.id, r, 100000, 100000, 'HUF', now(), now());
                    end loop;
                end loop;
                perform set_config('{$variable}', '', true);
            end \$\$;
        SQL);
    }
};
