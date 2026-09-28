<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A paid token lot carries its value (M6.4b PR 5 — HUMAN-QUEUE #52).
 *
 * A token package is a single-purpose voucher, sold at its net N plus VAT. The
 * liability booked at sale is N; every token that leaves the lot — consumed
 * or expired — releases its share of N to revenue. So:
 *
 * - a PURCHASE may carry `value_minor` + `value_currency` (the lot's N) and the
 *   `billing_document_id` it was paid through — unique, so a replayed payment
 *   credits the wallet once;
 * - an ALLOCATION carries `value_minor`: what it released, computed once at
 *   the moment it is written, from what is still standing on the lot. The
 *   allocation that empties a lot takes the whole remainder, so what a lot
 *   releases sums to exactly N.
 *
 * An unpriced lot — an admin grant through `/v1/tokens/purchase` — carries
 * none of it, and releases nothing: there was no money behind it.
 *
 * Both tables are append-only for the application role; the values are
 * written with the row and never after.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('token_transactions', function (Blueprint $table): void {
            $table->bigInteger('value_minor')->nullable();
            $table->char('value_currency', 3)->nullable();
            $table->uuid('billing_document_id')->nullable();
        });

        DB::statement(
            "alter table token_transactions add constraint token_transactions_value_on_paid_purchase
             check (
                 (value_minor is null and value_currency is null and billing_document_id is null)
                 or (kind = 'purchase' and value_minor >= 0 and value_currency is not null and billing_document_id is not null)
             )"
        );
        DB::statement(
            'create unique index token_transactions_one_lot_per_document
             on token_transactions (tenant_id, billing_document_id) where billing_document_id is not null'
        );

        Schema::table('token_allocations', function (Blueprint $table): void {
            $table->bigInteger('value_minor')->nullable();
        });

        DB::statement(
            'alter table token_allocations add constraint token_allocations_value_not_negative
             check (value_minor is null or value_minor >= 0)'
        );
    }

    public function down(): void
    {
        DB::statement('alter table token_allocations drop constraint if exists token_allocations_value_not_negative');

        Schema::table('token_allocations', function (Blueprint $table): void {
            $table->dropColumn('value_minor');
        });

        DB::statement('drop index if exists token_transactions_one_lot_per_document');
        DB::statement('alter table token_transactions drop constraint if exists token_transactions_value_on_paid_purchase');

        Schema::table('token_transactions', function (Blueprint $table): void {
            $table->dropColumn(['value_minor', 'value_currency', 'billing_document_id']);
        });
    }
};
