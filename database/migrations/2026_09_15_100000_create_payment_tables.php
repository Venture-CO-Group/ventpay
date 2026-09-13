<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payments (specifikáció 12): what we stored, what we tried, what came back.
 *
 * Three tables where one would do, on purpose. A payment is what the customer
 * owes for a document; an attempt is one conversation with the provider about
 * it. Collapsed into one row, a card that fails twice and then works leaves a
 * single `succeeded` and no record of the two refusals — which is exactly what
 * dunning needs to read, and exactly what a chargeback defence needs to show.
 *
 * No card data anywhere (SAQ-A, first prohibition). The brand and last four
 * digits are here because a customer identifies their own card by them; the
 * number, the CVC and the expiry never touch this database. All three are
 * named in .claude/rules/payments.md, and the expiry is the one that looks
 * harmless enough to slip in — a card about to run out is the provider's to
 * know about, and it tells us through a webhook when it stops working.
 *
 * No raw IP either — a country code only. The mandate needs to show where
 * consent was given, and an address that identifies a household is more than
 * that question needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('customer_id');
            // The provider's token. Not a card: it is useless outside the
            // account it belongs to, which is the whole point of SAQ-A.
            $table->string('gateway_token', 128);
            $table->string('provider', 32);
            // What a customer recognises their own card by, and nothing more.
            $table->string('brand', 32)->nullable();
            $table->string('last_four', 4)->nullable();
            $table->timestampTz('detached_at')->nullable();
            $table->string('detached_reason', 40)->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'customer_id'])
                ->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->unique(['tenant_id', 'provider', 'gateway_token']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'customer_id']);
        });

        Schema::create('mandates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('payment_method_id');
            // When, and to what text. Without both, a merchant-initiated
            // charge is disputable and we have nothing to answer with
            // (specifikáció 12.3).
            $table->timestampTz('accepted_at');
            $table->string('text_version', 40);
            $table->text('text');
            // Country, never the address it came from. "Where was consent
            // given" is answered by a country; an IP identifies a household,
            // and the twelfth prohibition says we do not keep one.
            $table->char('accepted_country', 2)->nullable();
            // The provider's own mandate reference, quoted on every MIT.
            $table->string('gateway_reference', 128)->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'payment_method_id'])
                ->references(['tenant_id', 'id'])->on('payment_methods')->cascadeOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'payment_method_id']);
        });

        DB::statement(
            "alter table mandates add constraint mandates_country_is_a_country
             check (accepted_country is null or accepted_country ~ '^[A-Z]{2}$')"
        );

        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('billing_document_id');
            $table->uuid('customer_id');
            $table->uuid('payment_method_id')->nullable();
            $table->uuid('mandate_id')->nullable();
            $table->string('state', 32);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            // What the provider calls it. Stored so a reconciliation can find
            // the same object from either side (M2.4).
            $table->string('gateway_reference', 128)->nullable();
            $table->string('failure_code', 40)->nullable();
            $table->timestampTz('settled_at')->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'billing_document_id'])
                ->references(['tenant_id', 'id'])->on('billing_documents')->restrictOnDelete();
            $table->foreign(['tenant_id', 'customer_id'])
                ->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
            // No cascade and no set-null: a payment method is detached, never
            // deleted, precisely so a settled payment keeps saying which card
            // paid it. Restricting makes that a rule rather than a habit.
            $table->foreign(['tenant_id', 'payment_method_id'])
                ->references(['tenant_id', 'id'])->on('payment_methods')->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'billing_document_id']);
            $table->index(['tenant_id', 'state']);
        });

        DB::statement(
            'alter table payments add constraint payments_amount_positive check (amount_minor > 0)'
        );

        // One live payment per document. A second one is how a customer is
        // charged twice for one invoice — and the index, not a check in the
        // code, is what survives two workers racing.
        DB::statement(
            "create unique index payments_one_live_per_document
             on payments (tenant_id, billing_document_id)
             where state <> 'failed' and state <> 'canceled'"
        );

        Schema::create('payment_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('payment_id');
            $table->unsignedSmallInteger('ordinal');
            // Derived from the internal operation (specifikáció 12.4) and
            // stored, so a repeated job sends the same key and the provider
            // does not charge twice.
            $table->string('idempotency_key', 120);
            $table->boolean('off_session');
            $table->string('state', 32);
            $table->string('failure_code', 40)->nullable();
            $table->string('gateway_reference', 128)->nullable();
            $table->timestampTz('attempted_at');
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'payment_id'])
                ->references(['tenant_id', 'id'])->on('payments')->cascadeOnDelete();
            $table->unique(['tenant_id', 'payment_id', 'ordinal']);
            // The same operation cannot be started twice, whatever the caller
            // believes: this is the guarantee behind "one attempt charges once".
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'payment_id']);
        });

        Schema::create('refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('payment_id');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('state', 32);
            $table->string('reason_code', 40);
            $table->string('failure_code', 40)->nullable();
            $table->string('gateway_reference', 128)->nullable();
            $table->timestampTz('refunded_at')->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'payment_id'])
                ->references(['tenant_id', 'id'])->on('payments')->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'payment_id']);
        });

        DB::statement(
            'alter table refunds add constraint refunds_amount_positive check (amount_minor > 0)'
        );

        Schema::create('disputes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('payment_id');
            $table->string('gateway_reference', 128);
            $table->string('state', 32);
            $table->string('reason', 60)->nullable();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->timestampTz('opened_at');
            $table->timestampTz('respond_by')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'payment_id'])
                ->references(['tenant_id', 'id'])->on('payments')->restrictOnDelete();
            $table->unique(['tenant_id', 'gateway_reference']);
            $table->unique(['tenant_id', 'id']);
        });

        foreach (['payment_methods', 'mandates', 'payments', 'payment_attempts', 'refunds', 'disputes'] as $table) {
            TenantPolicy::apply($table);
        }
    }

    public function down(): void
    {
        foreach (['disputes', 'refunds', 'payment_attempts', 'payments', 'mandates', 'payment_methods'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
