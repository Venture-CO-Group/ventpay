<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Connect V4b, the review's fixes.
 *
 * - `request_key` on merchant payments and refunds: the caller's
 *   `Idempotency-Key`, hashed with the caller's identity (as the idempotency
 *   store's fingerprint is, HUMAN-QUEUE #157), bound to the record. A request whose process died
 *   mid-call leaves its key's claim behind; the claim is taken over after it
 *   expires, and the retry then finds THIS record — and its provider key —
 *   instead of opening a second one (a second charge). Unique per tenant and
 *   world; null for a record no /v1 request made.
 * - An off-session charge is `processing` and names its account from its
 *   first committed moment, before the provider call: the account check
 *   widens to "or off-session".
 * - `needs_attention_at`: a payment the machines stopped on — no known outcome
 *   past the provider's memory of the key, a replay the guest's mandate no
 *   longer covers — waits for a person; the sweeper skips it.
 * - `provider_called_at` on a refund: the provider call left. Only such a row
 *   may adopt a refund read back from the provider by amount. A refund's own
 *   `needs_attention_at`: a replay the provider refused.
 * - `provider_detached_at` on a saved card: the provider side of a detach,
 *   which the sweeper retries with the card's own key; `needs_attention_at`
 *   when it cannot be sent at all.
 *
 * No backfill: nothing before this packet ever set a merchant card's
 * `detached_at` (V2b only wrote `null`; detaching ships with V4b), so no
 * existing row can look like an unfinished detach. A definitive refusal from
 * the provider also closes one after a single alert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('merchant_payments', function (Blueprint $table): void {
            $table->string('request_key', 255)->nullable();
            $table->timestampTz('needs_attention_at')->nullable();
        });
        DB::statement('create unique index merchant_payments_request_key_unique on merchant_payments (tenant_id, livemode, request_key) where request_key is not null');

        DB::statement('alter table merchant_payments drop constraint merchant_payments_account_check');
        DB::statement('alter table merchant_payments add constraint merchant_payments_account_check check (
            account_reference is null or checkout_reference is not null or intent_reference is not null or off_session
        )');

        Schema::table('merchant_refunds', function (Blueprint $table): void {
            $table->string('request_key', 255)->nullable();
            $table->timestampTz('provider_called_at')->nullable();
            $table->timestampTz('needs_attention_at')->nullable();
        });
        DB::statement('create unique index merchant_refunds_request_key_unique on merchant_refunds (tenant_id, livemode, request_key) where request_key is not null');

        Schema::table('merchant_payment_methods', function (Blueprint $table): void {
            $table->timestampTz('provider_detached_at')->nullable();
            $table->timestampTz('needs_attention_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('merchant_payment_methods', function (Blueprint $table): void {
            $table->dropColumn(['provider_detached_at', 'needs_attention_at']);
        });

        DB::statement('drop index if exists merchant_refunds_request_key_unique');
        Schema::table('merchant_refunds', function (Blueprint $table): void {
            $table->dropColumn(['request_key', 'provider_called_at', 'needs_attention_at']);
        });

        DB::statement('alter table merchant_payments drop constraint merchant_payments_account_check');
        DB::statement('alter table merchant_payments add constraint merchant_payments_account_check check (
            account_reference is null or checkout_reference is not null or intent_reference is not null
        )');

        DB::statement('drop index if exists merchant_payments_request_key_unique');
        Schema::table('merchant_payments', function (Blueprint $table): void {
            $table->dropColumn(['request_key', 'needs_attention_at']);
        });
    }
};
