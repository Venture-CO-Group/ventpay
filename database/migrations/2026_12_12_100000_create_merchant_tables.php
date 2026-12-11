<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Connect V2a (ADR 0012 1., owner decisions 2026-12-11): the tenant's
 * merchants — a salon that takes its guests' money into its own provider
 * account — and that account.
 *
 * Born mode-scoped (ADR 0004): a test merchant never points at a live one,
 * and the world is in the keys as well as in RLS — the foreign key from the
 * account to its merchant names the world, so it holds even where RLS is
 * bypassed.
 *
 * What is deliberately NOT here: the merchant's legal name, tax number,
 * address, representative, e-mail and phone. They are prefill for the
 * provider's onboarding and go on to it; KYC is the provider's (D2), and a
 * copy here would be personal data with nobody's retention rule.
 */
return new class extends Migration
{
    private const STATUSES = ['not_started', 'in_progress', 'pending_verification', 'active', 'restricted', 'rejected', 'disconnected'];

    private const DISABLED_REASONS = ['requirements_overdue', 'verification_pending', 'under_review', 'rejected', 'other'];

    public function up(): void
    {
        Schema::create('merchants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            // `<app-prefix>:<opaque-id>`, the customer_ref rule.
            $table->string('external_ref', 140);
            $table->string('display_name', 120);
            $table->char('country', 2);
            $table->char('currency', 3);
            $table->string('business_category', 40);
            // The last state read back from the provider (4th prohibition:
            // never a webhook payload's word).
            $table->string('status', 24);
            $table->boolean('charges_enabled')->default(false);
            $table->boolean('payouts_enabled')->default(false);
            // ventPay's requirement codes, four lists; never the provider's.
            $table->jsonb('requirements');
            $table->string('disabled_reason', 32)->nullable();
            $table->timestampTz('current_deadline')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'external_ref']);
            // What the world-aware foreign keys point at.
            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->index(['tenant_id', 'livemode', 'created_at', 'id'], 'merchants_paging_index');
        });

        DB::statement("alter table merchants add constraint merchants_status_check check (status in ('".implode("','", self::STATUSES)."'))");
        DB::statement("alter table merchants add constraint merchants_disabled_reason_check check (disabled_reason is null or disabled_reason in ('".implode("','", self::DISABLED_REASONS)."'))");
        DB::statement("alter table merchants add constraint merchants_requirements_shape_check check (jsonb_typeof(requirements) = 'object')");
        DB::statement("alter table merchants add constraint merchants_country_check check (country ~ '^[A-Z]{2}$')");
        DB::statement("alter table merchants add constraint merchants_currency_check check (currency ~ '^[A-Z]{3}$')");

        Schema::create('merchant_gateway_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            // The provider's name and its account id live here and in the
            // adapter only; `/v1` never shows either (7th prohibition).
            $table->string('provider', 32);
            $table->string('account_reference', 128);
            $table->timestampsTz();

            // One account per merchant per world.
            $table->unique(['tenant_id', 'livemode', 'merchant_id']);
            $table->unique(['provider', 'livemode', 'account_reference']);
        });

        DB::statement('alter table merchant_gateway_accounts add constraint merchant_gateway_accounts_merchant_id_same_mode
            foreign key (tenant_id, livemode, merchant_id) references merchants (tenant_id, livemode, id) on delete restrict');

        // A session handed out, never its secret (ADR 0012 14. (c)): the
        // record that a key was used, so a repeat answers with the same
        // session WITHOUT `client_bootstrap` (the `checkout-sessions.url`
        // precedent), and the trail of who was given access when.
        Schema::create('merchant_onboarding_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            // sha256 of the caller's Idempotency-Key, not the key itself.
            $table->char('idempotency_key_hash', 64);
            $table->jsonb('components');
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'merchant_id', 'idempotency_key_hash']);
        });

        DB::statement('alter table merchant_onboarding_sessions add constraint merchant_onboarding_sessions_merchant_id_same_mode
            foreign key (tenant_id, livemode, merchant_id) references merchants (tenant_id, livemode, id) on delete restrict');
        DB::statement("alter table merchant_onboarding_sessions add constraint merchant_onboarding_sessions_components_check check (jsonb_typeof(components) = 'array')");

        foreach (['merchants', 'merchant_gateway_accounts', 'merchant_onboarding_sessions'] as $table) {
            TenantPolicy::apply($table, ['select', 'insert', 'update']);
            ModePolicy::apply($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_onboarding_sessions');
        Schema::dropIfExists('merchant_gateway_accounts');
        Schema::dropIfExists('merchants');
    }
};
