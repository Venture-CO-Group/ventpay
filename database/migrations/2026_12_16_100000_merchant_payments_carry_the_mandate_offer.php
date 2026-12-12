<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Connect V4a (ADR 0012 7., 12.3): a payment that saves the guest's card
 * carries the mandate OFFER — the text and version the consumer app sent, the
 * purposes and the per-charge ceiling. It becomes a `merchant_mandates` row
 * only from the provider's read-back confirmation that the card was kept.
 *
 * All five columns are null together, or all set together. Money is BIGINT
 * minor units in the payment's own currency; no float.
 *
 * `account_reference`: the merchant's provider account the checkout was opened
 * on, written with the checkout reference. An event is held against THIS
 * account, so a merchant who reconnects with a new account does not strand the
 * payments opened on the old one (ADR 0012 14., B1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_payments', function (Blueprint $table): void {
            $table->string('save_for', 16)->nullable();
            $table->string('mandate_text_version', 64)->nullable();
            $table->text('mandate_text')->nullable();
            $table->jsonb('mandate_purposes')->nullable();
            $table->bigInteger('mandate_max_amount_minor')->nullable();
            $table->string('account_reference', 128)->nullable();
        });

        DB::statement('alter table merchant_payments add constraint merchant_payments_account_check check (account_reference is null or checkout_reference is not null)');

        DB::statement("alter table merchant_payments add constraint merchant_payments_mandate_offer_check check (
            (save_for is null and mandate_text_version is null and mandate_text is null and mandate_purposes is null and mandate_max_amount_minor is null)
            or (save_for = 'off_session' and mandate_text_version is not null and mandate_text is not null
                and jsonb_typeof(mandate_purposes) = 'array' and jsonb_array_length(mandate_purposes) > 0
                and mandate_max_amount_minor > 0)
        )");
    }

    public function down(): void
    {
        DB::statement('alter table merchant_payments drop constraint if exists merchant_payments_mandate_offer_check');
        DB::statement('alter table merchant_payments drop constraint if exists merchant_payments_account_check');

        Schema::table('merchant_payments', function (Blueprint $table): void {
            $table->dropColumn(['save_for', 'mandate_text_version', 'mandate_text', 'mandate_purposes', 'mandate_max_amount_minor', 'account_reference']);
        });
    }
};
