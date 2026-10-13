<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HUMAN-QUEUE #119: card collection on the provider's hosted page.
 *
 * `gateway_customers` is the link the charge path was missing: a provider
 * charges a card that hangs from ITS customer, and until now our own customer
 * id was sent where the provider's belonged. Keyed by mode as well as by
 * provider — a test-mode customer does not exist for the live key of the same
 * account, and reusing one after the switch would be a refused charge.
 *
 * `checkout_sessions` is ours: who started it, for what (the caller's own
 * label), and how it ended. The page's URL is not kept — it is handed to the
 * caller once, and a stored copy is a bearer link nobody needs.
 *
 * Expand-only: two new tables, and the owner table's closed list of kinds
 * grows by three.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_customers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('customer_id');
            $table->string('provider', 32);
            $table->boolean('livemode');
            $table->string('gateway_reference', 128);
            $table->timestampTz('created_at');

            $table->foreign(['tenant_id', 'customer_id'])
                ->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->unique(['tenant_id', 'customer_id', 'provider', 'livemode']);
            $table->unique(['tenant_id', 'provider', 'livemode', 'gateway_reference']);
        });

        TenantPolicy::apply('gateway_customers', ['select', 'insert']);

        Schema::create('checkout_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('customer_id');
            $table->string('client_reference', 191);
            $table->string('idempotency_key', 191);
            $table->string('provider', 32);
            $table->string('gateway_reference', 128)->nullable();
            $table->string('status', 16);
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('payment_method_id')->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'customer_id'])
                ->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['tenant_id', 'payment_method_id'])
                ->references(['tenant_id', 'id'])->on('payment_methods')->restrictOnDelete();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->unique(['provider', 'gateway_reference']);
            $table->index(['tenant_id', 'customer_id']);
        });

        DB::statement(
            "alter table checkout_sessions add constraint checkout_sessions_status_known
             check (status in ('open', 'complete', 'expired'))"
        );
        // Complete means a card: the two move together or not at all.
        DB::statement(
            "alter table checkout_sessions add constraint checkout_sessions_complete_has_a_card
             check ((status = 'complete') = (completed_at is not null and payment_method_id is not null))"
        );

        TenantPolicy::apply('checkout_sessions', ['select', 'insert', 'update']);

        DB::statement('alter table gateway_object_owners drop constraint gateway_object_owners_kind_known');
        DB::statement(
            "alter table gateway_object_owners add constraint gateway_object_owners_kind_known
             check (object_kind in ('payment_intent', 'refund', 'dispute', 'checkout_session', 'setup_intent', 'customer'))"
        );
    }

    public function down(): void
    {
        DB::statement("delete from gateway_object_owners where object_kind in ('checkout_session', 'setup_intent', 'customer')");
        DB::statement('alter table gateway_object_owners drop constraint gateway_object_owners_kind_known');
        DB::statement(
            "alter table gateway_object_owners add constraint gateway_object_owners_kind_known
             check (object_kind in ('payment_intent', 'refund', 'dispute'))"
        );

        Schema::dropIfExists('checkout_sessions');
        Schema::dropIfExists('gateway_customers');
    }
};
