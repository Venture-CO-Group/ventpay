<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Connect V4c (ADR 0012 7., 14. (d)(e)): the payment link, and the index
 * that turns a token-page address into its tenant.
 *
 * `merchant_payment_links` is tenant- and world-scoped like every merchant
 * table. Each opening of `/m/pay/{token}` is a merchant payment of its own
 * (`merchant_payments.payment_link_id`); `current_payment_id` is the one
 * whose hosted page is live, `merchant_payment_id` the one that paid.
 *
 * `public_link_routes` (ADR 0007) is deliberately OUTSIDE row-level security:
 * a request on a token page carries no tenant — the token is all it has —
 * so the tenant is found here, by the token's SHA-256, before anything is
 * bound. It holds a hash, a kind, an id and a tenant; never the token, never
 * money, never a guest.
 */
return new class extends Migration
{
    private const PURPOSES = ['deposit', 'balance', 'full', 'pass'];

    public function up(): void
    {
        Schema::create('merchant_payment_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->uuid('customer_id');
            $table->string('purpose', 16);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('description', 255)->nullable();
            $table->string('external_ref', 255)->nullable();
            // The card-saving offer the guest is shown on `/m/pay` (12.3);
            // accepted there or not at all.
            $table->string('save_for', 16)->nullable();
            $table->string('mandate_text_version', 64)->nullable();
            $table->text('mandate_text')->nullable();
            $table->jsonb('mandate_purposes')->nullable();
            $table->bigInteger('mandate_max_amount_minor')->nullable();
            $table->string('status', 16);
            $table->uuid('current_payment_id')->nullable();
            $table->uuid('merchant_payment_id')->nullable();
            $table->integer('openings')->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            // The caller's Idempotency-Key, hashed with the caller (as the
            // refunds' is): a retry finds this link, never a second one.
            $table->char('request_key', 64)->nullable();
            // The body the key was first used with (review SHOULD 4).
            $table->char('request_hash', 64)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->unique(['tenant_id', 'livemode', 'request_key']);
            $table->index(['tenant_id', 'livemode', 'merchant_id']);
        });

        Schema::table('merchant_payments', function (Blueprint $table): void {
            $table->uuid('payment_link_id')->nullable();
            // When the guest accepted the mandate on ventPay's own page
            // (`/m/pay`): the confirmation the card is kept on when the hosted
            // page could not echo the text (ADR 0012 7.).
            $table->timestampTz('mandate_accepted_at')->nullable();
            // What the hosted page shows beside its button and must echo back
            // (review B1): the full text, or — for a text too long for it — a
            // versioned sentence naming the merchant. Null: the full text.
            $table->text('mandate_checkout_text')->nullable();
            $table->index(['tenant_id', 'livemode', 'payment_link_id']);
        });

        // A mandate-bearing opening's `/r/` link is good for one visit (review
        // B1 (c)): consumed by deleting it — the grant the table already has.
        Schema::table('payment_action_links', function (Blueprint $table): void {
            $table->boolean('single_use')->default(false);
        });

        Schema::create('public_link_routes', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary();
            $table->string('kind', 32);
            $table->uuid('tenant_id');
            $table->boolean('livemode');
            $table->uuid('resource_id');
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at');

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Review SHOULD 9: read by token from anywhere — the request has no
        // tenant yet — but written only for the tenant bound: a route can
        // never be planted on another tenant's resource. No update, no delete.
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        if (preg_match('/^[a-z_][a-z0-9_.]*$/', $variable) !== 1) {
            throw new RuntimeException("Refusing to use '{$variable}' as a setting name.");
        }

        DB::statement('alter table public_link_routes enable row level security');
        DB::statement('alter table public_link_routes force row level security');
        DB::statement('create policy public_link_resolve on public_link_routes for select using (true)');
        DB::statement("create policy public_link_register on public_link_routes for insert
            with check (tenant_id = nullif(current_setting('{$variable}', true), '')::uuid)");

        foreach (['merchant_id' => 'merchants', 'customer_id' => 'customers'] as $column => $parent) {
            DB::statement("alter table merchant_payment_links add constraint merchant_payment_links_{$column}_same_mode
                foreign key (tenant_id, livemode, {$column}) references {$parent} (tenant_id, livemode, id) on delete restrict");
        }

        foreach (['current_payment_id', 'merchant_payment_id'] as $column) {
            DB::statement("alter table merchant_payment_links add constraint merchant_payment_links_{$column}_same_mode
                foreign key (tenant_id, livemode, {$column}) references merchant_payments (tenant_id, livemode, id) on delete restrict");
        }

        DB::statement('alter table merchant_payments add constraint merchant_payments_payment_link_id_same_mode
            foreign key (tenant_id, livemode, payment_link_id) references merchant_payment_links (tenant_id, livemode, id) on delete restrict');

        $purposes = implode(',', array_map(fn (string $p): string => "'{$p}'", self::PURPOSES));
        $checks = [
            'purpose' => "purpose in ({$purposes})",
            'status' => "status in ('open','paid','expired','revoked')",
            'amount' => 'amount_minor > 0',
            'currency' => "currency ~ '^[A-Z]{3}$'",
            'openings' => 'openings >= 0',
            // A paid link names the payment that paid it; nothing else does.
            'paid' => "(status = 'paid') = (merchant_payment_id is not null and paid_at is not null)",
            // The offer is whole or absent.
            'mandate' => "(save_for is null and mandate_text is null and mandate_text_version is null and mandate_purposes is null and mandate_max_amount_minor is null)
                or (save_for = 'off_session' and mandate_text is not null and mandate_text_version is not null
                    and jsonb_typeof(mandate_purposes) = 'array' and jsonb_array_length(mandate_purposes) > 0 and mandate_max_amount_minor > 0)",
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("alter table merchant_payment_links add constraint merchant_payment_links_{$name}_check check ({$expression})");
        }

        DB::statement("alter table public_link_routes add constraint public_link_routes_kind_check check (kind in ('merchant_payment_link'))");
        DB::statement("alter table public_link_routes add constraint public_link_routes_hash_check check (token_hash ~ '^[0-9a-f]{64}$')");

        TenantPolicy::apply('merchant_payment_links', ['select', 'insert', 'update']);
        ModePolicy::apply('merchant_payment_links');

        // Select to resolve a token, insert to issue one. No update and no
        // delete: a token names one resource for as long as it lives, and an
        // update grant would be a grant to re-point another tenant's page.
        $role = (string) Config::get('ventpay.tenancy.app_role');
        DB::statement("grant select, insert on public_link_routes to {$role}");
    }

    public function down(): void
    {
        DB::statement('alter table merchant_payments drop constraint if exists merchant_payments_payment_link_id_same_mode');
        Schema::table('merchant_payments', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'livemode', 'payment_link_id']);
            $table->dropColumn(['payment_link_id', 'mandate_accepted_at', 'mandate_checkout_text']);
        });
        Schema::dropIfExists('public_link_routes');
        Schema::table('payment_action_links', function (Blueprint $table): void {
            $table->dropColumn('single_use');
        });
        Schema::dropIfExists('merchant_payment_links');
    }
};
