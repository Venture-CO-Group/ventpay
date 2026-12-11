<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Connect V2b (ADR 0012 1., 2., 6.): the mirror of a merchant's guest money.
 *
 * MIRROR, not books. The money is the merchant's, on the merchant's provider
 * account (direct charge); none of it is Venture CO's revenue, so none of it
 * reaches `journal_entries` (ADR 0012 6., the golden fixture says so). These
 * tables follow the provider's read-back state and nothing else.
 *
 * Born mode-scoped (ADR 0004): every child names its parent together with the
 * world, so a test refund cannot hang on a live payment even where RLS is
 * bypassed. Money is BIGINT minor units + CHAR(3), never a float.
 *
 * Nothing here is card data: brand, last four and expiry from the provider's
 * read-back object only (2nd prohibition, owner decision 2026-10-14 D1). The
 * mandate keeps the text the guest accepted and the COUNTRY of their request,
 * never the IP (12th prohibition).
 */
return new class extends Migration
{
    private const PURPOSES = ['deposit', 'balance', 'full', 'pass'];

    private const PAYMENT_STATUSES = ['requires_payment_method', 'requires_action', 'processing', 'succeeded', 'partially_refunded', 'refunded', 'failed', 'canceled', 'expired'];

    private const FAILURE_CODES = ['card_declined', 'insufficient_funds', 'expired_card', 'incorrect_cvc', 'authentication_failed', 'processing_error', 'other'];

    private const REFUND_STATUSES = ['pending', 'succeeded', 'failed', 'canceled'];

    private const DISPUTE_STATUSES = ['needs_response', 'under_review', 'won', 'lost'];

    private const DISPUTE_REASONS = ['fraudulent', 'not_received', 'not_as_described', 'duplicate', 'canceled', 'credit_not_processed', 'unrecognized', 'other'];

    private const CARD_BRANDS = ['visa', 'mastercard', 'amex', 'jcb', 'unionpay', 'diners', 'discover', 'other'];

    private const TABLES = ['merchant_customers', 'merchant_mandates', 'merchant_payment_methods', 'merchant_payments', 'merchant_refunds', 'merchant_disputes'];

    public function up(): void
    {
        // The guest (a platform-level `customers` row) as the merchant's
        // provider account knows them: one per merchant and world.
        Schema::create('merchant_customers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->uuid('customer_id');
            // The provider's customer id on the merchant's account; never in /v1.
            $table->string('provider_reference', 128);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'merchant_id', 'customer_id']);
            $table->unique(['tenant_id', 'livemode', 'merchant_id', 'provider_reference']);
            $table->unique(['tenant_id', 'livemode', 'id']);
        });

        // What the guest agreed to for later, merchant-initiated charges (12.3,
        // ADR 0012 14. (a)): per merchant, with purposes and a ceiling.
        Schema::create('merchant_mandates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->uuid('customer_id');
            $table->string('text_version', 64);
            $table->text('text');
            $table->jsonb('purposes');
            $table->bigInteger('max_amount_minor');
            $table->char('currency', 3);
            $table->timestampTz('accepted_at');
            // ISO country of the guest's request on ventPay's own page; never the IP.
            $table->char('accepted_country', 2)->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            // What a card's foreign key names: the mandate of THIS merchant
            // and THIS guest (ADR 0012 14. (a)), not merely one of the tenant's.
            $table->unique(['tenant_id', 'livemode', 'merchant_id', 'customer_id', 'id'], 'merchant_mandates_owner_unique');
        });

        Schema::create('merchant_payment_methods', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->uuid('customer_id');
            $table->uuid('mandate_id');
            // `merchant`: saved on the merchant's account (V4); `platform`:
            // cloned from a platform-level card at charge time (V6).
            $table->string('scope', 16);
            $table->string('type', 16);
            $table->string('brand', 16);
            $table->char('last4', 4);
            $table->smallInteger('exp_month');
            $table->smallInteger('exp_year');
            $table->string('provider_reference', 128);
            $table->timestampTz('detached_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'merchant_id', 'provider_reference']);
            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->unique(['tenant_id', 'livemode', 'merchant_id', 'customer_id', 'id'], 'merchant_payment_methods_owner_unique');
        });

        Schema::create('merchant_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->uuid('customer_id');
            $table->uuid('payment_method_id')->nullable();
            $table->string('purpose', 16);
            $table->string('status', 32);
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->bigInteger('amount_refunded_minor')->default(0);
            // ADR 0012 2.: from the tenant's setting only, one rounding, 0 until #153.
            $table->bigInteger('platform_fee_minor')->default(0);
            $table->bigInteger('platform_fee_refunded_minor')->default(0);
            // Informational, from the provider's read-back balance transaction (3.4 (d)).
            $table->bigInteger('provider_fee_minor')->nullable();
            $table->boolean('off_session')->default(false);
            $table->string('failure_code', 32)->nullable();
            $table->boolean('disputed')->default(false);
            $table->string('external_ref', 255)->nullable();
            // ventPay's OWN provider objects, the only keys an incoming event
            // may resolve by (ADR 0012 11., security review B1). Never metadata.
            $table->string('provider', 32);
            $table->string('checkout_reference', 128)->nullable();
            $table->string('intent_reference', 128)->nullable();
            $table->string('charge_reference', 128)->nullable();
            $table->timestampTz('succeeded_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->index(['tenant_id', 'livemode', 'merchant_id', 'created_at', 'id'], 'merchant_payments_paging_index');
        });

        foreach (['checkout_reference', 'intent_reference', 'charge_reference'] as $column) {
            DB::statement("create unique index merchant_payments_{$column}_unique on merchant_payments (provider, livemode, {$column}) where {$column} is not null");
        }

        Schema::create('merchant_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_payment_id');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            // This refund's largest-remainder share of the platform fee (ADR 0012 2.).
            $table->bigInteger('platform_fee_refunded_minor');
            $table->string('status', 16);
            // `api`: through ventPay; `provider`: out of band, on the provider's dashboard (3.4 (b)).
            $table->string('origin', 16);
            $table->string('provider', 32);
            // Null while a refund ventPay opened is on its way to the
            // provider: the row (and its id, the provider idempotency key
            // `merchant-refund:<id>`, ADR 0012 12.) exists BEFORE the call, so
            // a crash between the two cannot become a second refund.
            $table->string('provider_reference', 128)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->index(['tenant_id', 'livemode', 'merchant_payment_id'], 'merchant_refunds_payment_index');
        });

        DB::statement('create unique index merchant_refunds_provider_reference_unique on merchant_refunds (provider, livemode, provider_reference) where provider_reference is not null');

        // The provider's dispute on the merchant's account, mirrored. No ledger
        // entry and no entitlement decision on it (ADR 0012 3.4 (c)).
        Schema::create('merchant_disputes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_payment_id');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            // ventPay's closed list, never the provider's code or free text.
            $table->string('reason_code', 32);
            $table->string('status', 16);
            $table->string('provider', 32);
            $table->string('provider_reference', 128);
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['provider', 'livemode', 'provider_reference']);
            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->index(['tenant_id', 'livemode', 'merchant_payment_id'], 'merchant_disputes_payment_index');
        });

        $this->sameMode('merchant_customers', 'merchant_id', 'merchants');
        $this->sameMode('merchant_customers', 'customer_id', 'customers');
        $this->sameMode('merchant_mandates', 'merchant_id', 'merchants');
        $this->sameMode('merchant_mandates', 'customer_id', 'customers');
        $this->sameMode('merchant_payment_methods', 'merchant_id', 'merchants');
        $this->sameMode('merchant_payment_methods', 'customer_id', 'customers');
        // The card's mandate is this merchant's and this guest's.
        DB::statement('alter table merchant_payment_methods add constraint merchant_payment_methods_mandate_owner
            foreign key (tenant_id, livemode, merchant_id, customer_id, mandate_id)
            references merchant_mandates (tenant_id, livemode, merchant_id, customer_id, id) on delete restrict');
        $this->sameMode('merchant_payments', 'merchant_id', 'merchants');
        $this->sameMode('merchant_payments', 'customer_id', 'customers');
        // A payment charges a card of ITS merchant and ITS guest, never another
        // guest's (ADR 0012 14. (a)); with no card the key is not checked.
        DB::statement('alter table merchant_payments add constraint merchant_payments_payment_method_owner
            foreign key (tenant_id, livemode, merchant_id, customer_id, payment_method_id)
            references merchant_payment_methods (tenant_id, livemode, merchant_id, customer_id, id) on delete restrict');
        $this->sameMode('merchant_refunds', 'merchant_payment_id', 'merchant_payments');
        $this->sameMode('merchant_disputes', 'merchant_payment_id', 'merchant_payments');

        $this->check('merchant_mandates', 'purposes_shape', "jsonb_typeof(purposes) = 'array' and jsonb_array_length(purposes) > 0");
        $this->check('merchant_mandates', 'max_amount', 'max_amount_minor > 0');
        $this->check('merchant_mandates', 'currency', "currency ~ '^[A-Z]{3}$'");
        $this->check('merchant_mandates', 'country', "accepted_country is null or accepted_country ~ '^[A-Z]{2}$'");

        $this->check('merchant_payment_methods', 'scope', "scope in ('merchant','platform')");
        $this->check('merchant_payment_methods', 'type', "type in ('card')");
        $this->check('merchant_payment_methods', 'brand', $this->in('brand', self::CARD_BRANDS));
        $this->check('merchant_payment_methods', 'last4', "last4 ~ '^[0-9]{4}$'");
        $this->check('merchant_payment_methods', 'exp_month', 'exp_month between 1 and 12');
        $this->check('merchant_payment_methods', 'exp_year', 'exp_year between 2000 and 2200');

        foreach (['merchant_payments', 'merchant_refunds', 'merchant_disputes'] as $table) {
            // A gateway driver's name, never free text.
            $this->check($table, 'provider', "provider ~ '^[a-z][a-z0-9_]{1,31}$'");
        }

        $this->check('merchant_payments', 'purpose', $this->in('purpose', self::PURPOSES));
        $this->check('merchant_payments', 'status', $this->in('status', self::PAYMENT_STATUSES));
        $this->check('merchant_payments', 'failure_code', 'failure_code is null or '.$this->in('failure_code', self::FAILURE_CODES));
        $this->check('merchant_payments', 'currency', "currency ~ '^[A-Z]{3}$'");
        $this->check('merchant_payments', 'amount', 'amount_minor > 0');
        $this->check('merchant_payments', 'refunded', 'amount_refunded_minor between 0 and amount_minor');
        // Strictly less than the charge (the provider: positive and less than
        // the amount), or none at all.
        $this->check('merchant_payments', 'platform_fee', 'platform_fee_minor >= 0 and platform_fee_minor < amount_minor');
        $this->check('merchant_payments', 'platform_fee_refunded', 'platform_fee_refunded_minor between 0 and platform_fee_minor');
        $this->check('merchant_payments', 'provider_fee', 'provider_fee_minor is null or provider_fee_minor >= 0');

        $this->check('merchant_refunds', 'status', $this->in('status', self::REFUND_STATUSES));
        $this->check('merchant_refunds', 'origin', "origin in ('api','provider')");
        // Only a refund ventPay opened can be waiting for its reference.
        $this->check('merchant_refunds', 'reference', "provider_reference is not null or origin = 'api'");
        $this->check('merchant_refunds', 'currency', "currency ~ '^[A-Z]{3}$'");
        $this->check('merchant_refunds', 'amount', 'amount_minor > 0');
        $this->check('merchant_refunds', 'platform_fee_refunded', 'platform_fee_refunded_minor >= 0');

        $this->check('merchant_disputes', 'status', $this->in('status', self::DISPUTE_STATUSES));
        $this->check('merchant_disputes', 'reason_code', $this->in('reason_code', self::DISPUTE_REASONS));
        $this->check('merchant_disputes', 'currency', "currency ~ '^[A-Z]{3}$'");
        $this->check('merchant_disputes', 'amount', 'amount_minor > 0');

        foreach (self::TABLES as $table) {
            TenantPolicy::apply($table, ['select', 'insert', 'update']);
            ModePolicy::apply($table);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function sameMode(string $child, string $column, string $parent): void
    {
        DB::statement("alter table {$child} add constraint {$child}_{$column}_same_mode
            foreign key (tenant_id, livemode, {$column}) references {$parent} (tenant_id, livemode, id) on delete restrict");
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("alter table {$table} add constraint {$table}_{$name}_check check ({$expression})");
    }

    /**
     * @param  list<string>  $values
     */
    private function in(string $column, array $values): string
    {
        return "{$column} in ('".implode("','", $values)."')";
    }
};
