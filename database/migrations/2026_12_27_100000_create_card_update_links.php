<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M7.6 (ADR 0007): the hosted card update link, `/p/card/{token}`.
 *
 * `card_update_links` is per world. One row per link: bound to a customer and
 * a subscription, 72 hours, used once — by the first confirmed card saved on
 * the checkout THIS link opened (`setup_session_id`). Only the token's
 * SHA-256 is here; the token itself is handed out once. One live link per
 * subscription, held by a partial unique index; a new one revokes the old.
 *
 * `checkout_sessions` learns which provider customer its page was opened for
 * and which one the read-back named when it completed: the link binds to the
 * read-back's customer, never to the webhook's word.
 *
 * Expand-only: one new table, two nullable columns, one more token kind.
 */
return new class extends Migration
{
    private const KINDS_BEFORE = ['merchant_payment_link', 'merchant_onboarding', 'merchant_onboarding_refresh', 'cancellation'];

    public function up(): void
    {
        Schema::create('card_update_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('customer_id');
            $table->uuid('subscription_id');
            // The document a dunning link is about: the amount the page shows.
            $table->uuid('billing_document_id')->nullable();
            $table->char('token_hash', 64)->unique();
            $table->string('origin', 16);
            $table->string('locale', 8)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            // Who withdrew it, as `type:id`, and the code why (never free text).
            $table->string('revoked_by_sub', 191)->nullable();
            $table->string('revoke_reason', 32)->nullable();
            $table->string('created_by', 191)->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestampTz('last_opened_at')->nullable();
            // The checkout this link opened last (ours, not the provider's id),
            // the provider customer it was opened for, and how many it opened.
            $table->uuid('setup_session_id')->nullable();
            $table->string('gateway_customer_id', 255)->nullable();
            $table->unsignedInteger('checkout_count')->default(0);
            $table->uuid('payment_method_id')->nullable();
            // The caller's Idempotency-Key, hashed with the caller.
            $table->char('request_key', 64)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->unique(['tenant_id', 'livemode', 'request_key']);
            $table->index(['tenant_id', 'livemode', 'customer_id']);
        });

        // ADR 0007: one live link per subscription.
        DB::statement('create unique index card_update_links_one_active on card_update_links
            (tenant_id, livemode, subscription_id) where used_at is null and revoked_at is null');

        DB::statement('alter table card_update_links add constraint card_update_links_subscription_fk
            foreign key (tenant_id, subscription_id) references subscriptions (tenant_id, id) on delete cascade');
        DB::statement('alter table card_update_links add constraint card_update_links_customer_fk
            foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete cascade');

        $checks = [
            'origin' => "origin in ('api','dunning')",
            'token_hash' => "token_hash ~ '^[0-9a-f]{64}\$'",
            'request_key' => "request_key is null or request_key ~ '^[0-9a-f]{64}\$'",
            // Used and revoked are two ends, never both.
            'ended' => 'used_at is null or revoked_at is null',
            // A used link names the card and the checkout that used it.
            'used' => 'used_at is null or (payment_method_id is not null and setup_session_id is not null)',
            'revoked' => '(revoked_at is null) = (revoke_reason is null)',
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("alter table card_update_links add constraint card_update_links_{$name}_check check ({$expression})");
        }

        TenantPolicy::apply('card_update_links', ['select', 'insert', 'update']);
        ModePolicy::apply('card_update_links');

        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->string('gateway_customer_reference', 255)->nullable();
            $table->string('confirmed_customer_reference', 255)->nullable();
        });

        $this->kinds([...self::KINDS_BEFORE, 'card_update']);
    }

    public function down(): void
    {
        DB::statement("delete from public_link_routes where kind = 'card_update'");
        $this->kinds(self::KINDS_BEFORE);

        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->dropColumn(['gateway_customer_reference', 'confirmed_customer_reference']);
        });

        Schema::dropIfExists('card_update_links');
    }

    /** @param  list<string>  $kinds */
    private function kinds(array $kinds): void
    {
        $list = implode(',', array_map(fn (string $k): string => "'{$k}'", $kinds));

        DB::statement('alter table public_link_routes drop constraint if exists public_link_routes_kind_check');
        DB::statement("alter table public_link_routes add constraint public_link_routes_kind_check check (kind in ({$list}))");
    }
};
