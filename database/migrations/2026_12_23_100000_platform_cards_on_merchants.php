<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Connect V6b (ADR 0012 14. (a), HUMAN-QUEUE #169 — owner decision (b),
 * 2026-12-13): a guest's PLATFORM saved card, cloned onto a merchant's account
 * and attached to the guest's customer there, after the guest accepted the
 * merchant-addressed mandate on ventPay's own page.
 *
 * Expand-only; nothing existing is rewritten:
 *
 * - `merchant_payment_links.offer_saved_cards`: the consumer asked for the
 *   guest's own platform cards to be offered on the page. A column default —
 *   an ALTER … DEFAULT fills every existing row in the catalogue, whatever row
 *   level security lets the migrating role see (the schema owner is under
 *   FORCE RLS in production).
 * - `merchant_payment_methods.cloned_from_payment_method_id`: which platform
 *   card a `platform`-scope card was cloned from (ventPay's own id, never a
 *   provider reference); `provider_attached_at`: when the provider attached
 *   the card — by the first, successful guest-present charge (`setup_future_usage`), never
 *   before. Until then the card is not chargeable off-session and not listed.
 *   Nullable, so every existing `merchant`-scope row stays valid.
 * - `merchant_payments.guest_present`: the guest was on ventPay's page — a
 *   customer-present charge on a card ventPay had just cloned. Not an
 *   off-session payment in what `/v1` says, and not counted against the
 *   mandate's off-session daily limit.
 * - `merchant_off_platform_charges`: an OBSERVATION, not money — a charge on a
 *   card ventPay cloned, made outside ventPay (the merchant's own Dashboard),
 *   read back from the provider. No ledger entry, no money mirror row; ventPay
 *   ids and the card's brand and last four only.
 *
 * The clone's FK names the platform card on `(tenant_id, id)`: `payment_methods`
 * carries no `(tenant_id, livemode, id)` key to name, and building one on a live
 * table is a migration of its own; row level security keeps a world's rows apart
 * on every read the code makes.
 */
return new class extends Migration
{
    private const STATES = ['succeeded', 'processing', 'requires_action', 'failed', 'canceled'];

    public function up(): void
    {
        DB::statement('alter table merchant_payment_links add column offer_saved_cards boolean not null default false');
        DB::statement('alter table merchant_payments add column guest_present boolean not null default false');

        // A mandate given for a cloned platform card is PENDING until the first guest-present
        // charge on it succeeded (review BLOCKING): nothing may charge, list or attach the
        // card under it before. NULL = in force, as every existing mandate is.
        DB::statement('alter table merchant_mandates add column pending_since timestamptz null');

        Schema::table('merchant_payment_methods', function (Blueprint $table): void {
            $table->uuid('cloned_from_payment_method_id')->nullable();
            $table->timestampTz('provider_attached_at')->nullable();
            // A reused, already active clone: the newer consent waits here, pending, while the
            // card keeps the mandate in force (`mandate_id`) until the new first charge succeeds.
            $table->uuid('pending_mandate_id')->nullable();
        });

        // The waiting mandate is, like the card's own, this merchant's and this guest's, in this world.
        DB::statement('alter table merchant_payment_methods add constraint merchant_payment_methods_pending_mandate_owner
            foreign key (tenant_id, livemode, merchant_id, customer_id, pending_mandate_id)
            references merchant_mandates (tenant_id, livemode, merchant_id, customer_id, id) on delete restrict');
        DB::statement('alter table merchant_payment_methods add constraint merchant_payment_methods_cloned_from_foreign
            foreign key (tenant_id, cloned_from_payment_method_id) references payment_methods (tenant_id, id) on delete restrict');
        // A `platform` card says where it came from; a `merchant` one has no source here.
        DB::statement("alter table merchant_payment_methods add constraint merchant_payment_methods_clone_source_check
            check ((scope = 'platform') = (cloned_from_payment_method_id is not null))");
        // One live clone of a platform card per merchant and guest: a second acceptance
        // moves the mandate onto it, it does not clone again.
        DB::statement('create unique index merchant_payment_methods_one_live_clone on merchant_payment_methods
            (tenant_id, livemode, merchant_id, customer_id, cloned_from_payment_method_id)
            where cloned_from_payment_method_id is not null and detached_at is null');

        Schema::create('merchant_off_platform_charges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->uuid('customer_id');
            $table->uuid('merchant_payment_method_id');
            $table->string('provider', 32);
            // The provider's own references, read back: never in `/v1`, an event or the admin.
            $table->string('account_reference', 128);
            $table->string('intent_reference', 128);
            $table->string('charge_reference', 128)->nullable();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('state', 16);
            $table->timestampTz('detected_at');
            $table->timestampTz('last_seen_at');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            // A provider's object is one observation, however often an event names it.
            $table->unique(['provider', 'livemode', 'intent_reference']);
            $table->index(['tenant_id', 'livemode', 'merchant_id', 'detected_at'], 'merchant_off_platform_charges_merchant_index');
        });

        foreach (['merchant_id' => 'merchants', 'customer_id' => 'customers', 'merchant_payment_method_id' => 'merchant_payment_methods'] as $column => $parent) {
            DB::statement("alter table merchant_off_platform_charges add constraint merchant_off_platform_charges_{$column}_same_mode
                foreign key (tenant_id, livemode, {$column}) references {$parent} (tenant_id, livemode, id) on delete restrict");
        }

        $checks = [
            'state' => "state in ('".implode("','", self::STATES)."')",
            'amount' => 'amount_minor > 0',
            'currency' => "currency ~ '^[A-Z]{3}\$'",
            'provider' => "provider ~ '^[a-z][a-z0-9_]{1,31}\$'",
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("alter table merchant_off_platform_charges add constraint merchant_off_platform_charges_{$name}_check check ({$expression})");
        }

        // No delete: an observation is a fact that was seen.
        TenantPolicy::apply('merchant_off_platform_charges', ['select', 'insert', 'update']);
        ModePolicy::apply('merchant_off_platform_charges');
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_off_platform_charges');
        DB::statement('drop index if exists merchant_payment_methods_one_live_clone');
        DB::statement('alter table merchant_payment_methods drop constraint if exists merchant_payment_methods_clone_source_check');
        DB::statement('alter table merchant_payment_methods drop constraint if exists merchant_payment_methods_pending_mandate_owner');
        DB::statement('alter table merchant_payment_methods drop constraint if exists merchant_payment_methods_cloned_from_foreign');
        Schema::table('merchant_payment_methods', function (Blueprint $table): void {
            $table->dropColumn(['cloned_from_payment_method_id', 'provider_attached_at', 'pending_mandate_id']);
        });
        DB::statement('alter table merchant_mandates drop column if exists pending_since');
        DB::statement('alter table merchant_payments drop column if exists guest_present');
        DB::statement('alter table merchant_payment_links drop column if exists offer_saved_cards');
    }
};
