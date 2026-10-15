<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The command palette's indexes (ADR 0010). Expand-only: nothing is dropped
 * or changed, the indexes are built CONCURRENTLY so a deploy does not lock the
 * payment path's tables, and `IF NOT EXISTS` makes a half-finished run safe
 * to repeat. A failed concurrent build leaves an INVALID index — `down()`
 * drops by name either way.
 *
 * Prefix search only: `text_pattern_ops` serves `lower(col) like 'abc%'` in any
 * collation, and `%abc%` is never issued. The gateway reference and the
 * customer's external reference already have indexes that fit
 * (`payments (tenant_id, gateway_reference)`, the unique
 * `customers (tenant_id, livemode, external_ref)`).
 */
return new class extends Migration
{
    // CREATE INDEX CONCURRENTLY cannot run inside a transaction.
    public $withinTransaction = false;

    /** @var array<string, string> */
    private const INDEXES = [
        'customers_search_email' => 'customers (tenant_id, livemode, lower(email) text_pattern_ops)',
        'customers_search_name' => 'customers (tenant_id, livemode, lower(name) text_pattern_ops)',
        'payment_methods_search_last_four' => 'payment_methods (tenant_id, livemode, last_four)',
        'fiscal_documents_search_number' => 'fiscal_documents (tenant_id, livemode, number)',
        'fiscal_documents_search_external_id' => 'fiscal_documents (tenant_id, livemode, external_id)',
        'payments_search_gateway_reference' => 'payments (tenant_id, livemode, gateway_reference)',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $definition) {
            DB::statement("create index concurrently if not exists {$name} on {$definition}");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("drop index concurrently if exists {$name}");
        }
    }
};
