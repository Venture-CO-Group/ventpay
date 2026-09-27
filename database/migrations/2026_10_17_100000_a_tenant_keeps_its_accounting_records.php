<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tenant with accounting records cannot be deleted (M6.6c — HUMAN-QUEUE
 * #14, #48, #50).
 *
 * Every tenant-scoped table cascades from `tenants`, and a tenant delete
 * would have taken the billing documents, the tax determinations, the fiscal
 * documents and the ledger with it — eight years of accounting retention,
 * silently, in one statement (the archived PDFs would have stayed on disk
 * with nothing pointing at them). The application role cannot delete a
 * tenant; this makes the owner unable to as well while any such record
 * exists. Leaving is `ventpay:offboard-tenant`: access removed, customers
 * forgotten, records kept.
 *
 * The check sets the tenant session variable itself, locally: every table is
 * under FORCE row level security, and a trigger reading them without it
 * would see nothing and allow the delete.
 *
 * One deliberate way through: a session that says `ventpay.retention_purge =
 * on`. Erasing a tenant AFTER its retention has run out is a lawful and
 * deliberate act on the owner connection, and it must stay possible — but it
 * has to be said, not stumbled into.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->timestampTz('offboarded_at')->nullable();
        });

        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        // Into DDL, so held to the shape the tenant policies already require.
        if (preg_match('/^[a-z_]+\\.[a-z_]+$/', $variable) !== 1) {
            throw new RuntimeException("ventpay.tenancy.session_variable '{$variable}' is not a plain setting name.");
        }

        DB::statement(<<<SQL
            create or replace function ventpay_tenant_keeps_accounting_records() returns trigger as \$\$
            declare
                previous text := current_setting('{$variable}', true);
                kept boolean;
            begin
                if coalesce(current_setting('ventpay.retention_purge', true), '') = 'on' then
                    return old;
                end if;

                -- Local to the transaction, and put back before leaving: set and
                -- left, the rest of the caller's transaction would run as the
                -- deleted tenant, and its row level security would quietly
                -- filter to nothing.
                perform set_config('{$variable}', old.id::text, true);

                kept := exists (select 1 from billing_documents where tenant_id = old.id)
                    or exists (select 1 from fiscal_documents where tenant_id = old.id)
                    or exists (select 1 from journal_entries where tenant_id = old.id)
                    or exists (select 1 from payments where tenant_id = old.id)
                    or exists (select 1 from tax_determinations where tenant_id = old.id)
                    or exists (select 1 from audit_logs where tenant_id = old.id)
                    or exists (select 1 from kyc_profiles where tenant_id = old.id)
                    or exists (select 1 from payouts where tenant_id = old.id);

                perform set_config('{$variable}', coalesce(previous, ''), true);

                if kept then
                    raise exception 'Tenant % has accounting records; they are kept for the retention period. Offboard the tenant instead of deleting it.', old.id
                        using errcode = 'restrict_violation';
                end if;

                return old;
            end;
            \$\$ language plpgsql
            SQL);

        DB::statement(
            'create trigger tenants_keep_accounting_records before delete on tenants
             for each row execute function ventpay_tenant_keeps_accounting_records()'
        );

        // A TRUNCATE fires no row trigger, and `truncate tenants cascade`
        // would take everything the row trigger protects.
        DB::statement(<<<'SQL'
            create or replace function ventpay_tenants_refuse_truncate() returns trigger as $$
            begin
                if coalesce(current_setting('ventpay.retention_purge', true), '') = 'on' then
                    return null;
                end if;

                raise exception 'tenants cannot be truncated: tenants keep their accounting records'
                    using errcode = 'restrict_violation';
            end;
            $$ language plpgsql
            SQL);

        DB::statement(
            'create trigger tenants_refuse_truncate before truncate on tenants
             for each statement execute function ventpay_tenants_refuse_truncate()'
        );
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists tenants_refuse_truncate on tenants');
        DB::statement('drop function if exists ventpay_tenants_refuse_truncate()');
        DB::statement('drop trigger if exists tenants_keep_accounting_records on tenants');
        DB::statement('drop function if exists ventpay_tenant_keeps_accounting_records()');

        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('offboarded_at');
        });
    }
};
