<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The per-currency statement files (M7.11) ride the accounting report's
 * `report_exports` rows — the same async job table, the same tenant and mode
 * policies, the same signed download. A NULL currency is an accounting report;
 * a currency is a statement of that currency.
 *
 * Saving is idempotent in the database too: one QUEUED statement per asker,
 * currency, month, format and language, so two requests racing past the
 * application check cannot queue the same file twice. A finished or failed row
 * does not hold the key — a fresh request after one is a fresh file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_exports', function (Blueprint $table): void {
            $table->char('currency', 3)->nullable();
        });

        DB::statement("alter table report_exports add constraint report_exports_statement_format check (currency is null or format in ('csv', 'pdf'))");

        DB::statement(
            "create unique index report_exports_one_queued_statement
             on report_exports (tenant_id, livemode, admin_subject, currency, period_year, period_month, format, locale)
             where status = 'queued' and currency is not null"
        );
    }

    public function down(): void
    {
        DB::statement('drop index if exists report_exports_one_queued_statement');
        DB::statement('alter table report_exports drop constraint if exists report_exports_statement_format');

        Schema::table('report_exports', function (Blueprint $table): void {
            $table->dropColumn('currency');
        });
    }
};
