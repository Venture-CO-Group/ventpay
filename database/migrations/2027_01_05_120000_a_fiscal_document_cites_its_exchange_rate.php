<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The quotation a foreign-currency fiscal document states (M6.16).
 *
 * Nullable: forint documents have none, and the documents issued before this
 * column never stated one. Written with the first attempt and frozen from then
 * on — a retry is the same document, so it names the same rate. No foreign
 * key, as on `journal_entries.fx_rate_id`: a citation, not a dependency.
 * Expand only.
 */
return new class extends Migration
{
    private const TABLES = ['fiscal_documents', 'merchant_fiscal_documents'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("alter table {$table} add column fx_rate_id uuid");
        }

        DB::unprepared(<<<'SQL'
            create or replace function ventpay_fiscal_fx_rate_frozen()
            returns trigger
            language plpgsql
            as $$
            begin
                if old.fx_rate_id is not null and new.fx_rate_id is distinct from old.fx_rate_id then
                    raise exception 'Fiscal document % already states an exchange rate; it cannot become a different one.', old.id
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;
        SQL);

        foreach (self::TABLES as $table) {
            DB::statement(
                "create trigger {$table}_fx_rate_frozen before update on {$table}
                 for each row execute function ventpay_fiscal_fx_rate_frozen()"
            );
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("drop trigger {$table}_fx_rate_frozen on {$table}");
            DB::statement("alter table {$table} drop column fx_rate_id");
        }

        DB::statement('drop function if exists ventpay_fiscal_fx_rate_frozen()');
    }
};
