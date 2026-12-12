<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Connect V4b (ADR 0012 2., 12.).
 *
 * - An off-session charge has an intent and no checkout: the account it was
 *   made on is stored with the intent, so the account check widens to "with
 *   a checkout or an intent".
 * - The guest the issuer wants back pays on a new hosted page (ADR 0012 2.);
 *   the sweeper may have to open it after the request is gone, so the page's
 *   name and return addresses are kept with the payment. Not guest PII: the
 *   caller's own item name and its own `https` addresses.
 * - A refund's reason is kept with it: a replay with the refund's own key
 *   (`merchant-refund:<id>`) must be the same request, parameters included,
 *   or the provider refuses the key.
 */
return new class extends Migration
{
    private const REASONS = ['customer_request', 'duplicate', 'suspected_fraud', 'appointment_canceled_by_merchant'];

    public function up(): void
    {
        Schema::table('merchant_payments', function (Blueprint $table): void {
            $table->string('description', 255)->nullable();
            $table->string('success_url', 2048)->nullable();
            $table->string('cancel_url', 2048)->nullable();
        });

        DB::statement('alter table merchant_payments drop constraint merchant_payments_account_check');
        DB::statement('alter table merchant_payments add constraint merchant_payments_account_check check (
            account_reference is null or checkout_reference is not null or intent_reference is not null
        )');
        DB::statement("alter table merchant_payments add constraint merchant_payments_return_urls_check check (
            (success_url is null and cancel_url is null)
            or (success_url like 'https://%' and cancel_url like 'https://%')
        )");

        Schema::table('merchant_refunds', function (Blueprint $table): void {
            $table->string('reason', 40)->nullable();
        });

        DB::statement("alter table merchant_refunds add constraint merchant_refunds_reason_check check (
            reason is null or reason in ('".implode("','", self::REASONS)."')
        )");
    }

    public function down(): void
    {
        DB::statement('alter table merchant_refunds drop constraint if exists merchant_refunds_reason_check');

        Schema::table('merchant_refunds', function (Blueprint $table): void {
            $table->dropColumn('reason');
        });

        DB::statement('alter table merchant_payments drop constraint if exists merchant_payments_return_urls_check');
        DB::statement('alter table merchant_payments drop constraint merchant_payments_account_check');
        DB::statement('alter table merchant_payments add constraint merchant_payments_account_check check (account_reference is null or checkout_reference is not null)');

        Schema::table('merchant_payments', function (Blueprint $table): void {
            $table->dropColumn(['description', 'success_url', 'cancel_url']);
        });
    }
};
