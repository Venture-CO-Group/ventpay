<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * How many off-session charges a guest's mandate allows in one calendar day
 * (HUMAN-QUEUE #161 — owner decision, 2026-12-12: (b) a daily count, default
 * 1; ADR 0012 7.). Carried from the offer (the payment, the payment link) to
 * the mandate the provider's read-back records.
 *
 * A column default, not a backfill: an ALTER … DEFAULT fills every existing
 * row in the catalogue, whatever row-level security lets the migrating role
 * see (the schema owner is under FORCE RLS in production). Existing mandates
 * get the default, 1 — the decision's own value. On a payment or a link
 * without a mandate the value is unused.
 */
return new class extends Migration
{
    private const TABLES = ['merchant_mandates', 'merchant_payments', 'merchant_payment_links'];

    public function up(): void
    {
        $column = fn (string $table): string => $table === 'merchant_mandates' ? 'max_charges_per_day' : 'mandate_max_charges_per_day';

        foreach (self::TABLES as $table) {
            $name = $column($table);
            DB::statement("alter table {$table} add column {$name} smallint not null default 1");
            DB::statement("alter table {$table} add constraint {$table}_daily_limit_check check ({$name} between 1 and 10)");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            $name = $table === 'merchant_mandates' ? 'max_charges_per_day' : 'mandate_max_charges_per_day';
            DB::statement("alter table {$table} drop constraint if exists {$table}_daily_limit_check");
            DB::statement("alter table {$table} drop column if exists {$name}");
        }
    }
};
