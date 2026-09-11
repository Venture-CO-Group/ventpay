<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customers, and what billing needs to know about them.
 *
 * The address and the tax identity are separate rows rather than columns
 * because a document has to be reproducible: an invoice issued last March
 * carries the address the customer had last March, and a customer who moves
 * must not rewrite what was already issued. The billing profile points at the
 * rows that were current when it was written.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            // The consumer application's own identifier, so a subscription can
            // be found without ventPay ids leaking into their schema.
            $table->string('external_ref')->nullable();
            $table->string('name');
            $table->string('email')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'external_ref']);
            $table->index(['tenant_id', 'name']);
        });

        DB::statement('alter table customers add constraint customers_tenant_id_unique unique (tenant_id, id)');

        Schema::create('addresses', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('customer_id')->constrained('customers')->cascadeOnDelete();
            // Two letters, because that is what the tax rules read. Not a
            // free-text country name that has to be matched later.
            $table->char('country', 2);
            $table->string('postal_code')->nullable();
            $table->string('city')->nullable();
            $table->string('line1')->nullable();
            $table->string('line2')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'customer_id']);
        });

        DB::statement(
            'alter table addresses add constraint addresses_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete cascade'
        );

        DB::statement('alter table addresses add constraint addresses_tenant_id_unique unique (tenant_id, id)');

        Schema::create('tax_identities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('value');
            $table->char('country', 2);
            // When VIES last confirmed it. Null means never checked, which is
            // not the same as invalid — and the tax decision needs to tell
            // those apart (spec 11.3).
            $table->timestampTz('validated_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'customer_id', 'kind']);
        });

        DB::statement(
            'alter table tax_identities add constraint tax_identities_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete cascade'
        );

        DB::statement(
            'alter table tax_identities add constraint tax_identities_tenant_id_unique unique (tenant_id, id)'
        );

        Schema::create('customer_billing_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->char('currency', 3);
            $table->foreignUuid('billing_address_id')->nullable()->constrained('addresses')->nullOnDelete();
            $table->foreignUuid('tax_identity_id')->nullable()->constrained('tax_identities')->nullOnDelete();
            $table->string('invoice_email')->nullable();
            $table->timestampsTz();

            // One billing profile per customer for now; a second currency for
            // the same customer is a second customer until the specification
            // says otherwise.
            $table->unique(['tenant_id', 'customer_id']);
        });

        DB::statement(
            'alter table customer_billing_profiles add constraint billing_profiles_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete cascade'
        );

        DB::statement(
            'alter table customer_billing_profiles add constraint billing_profiles_address_same_tenant
             foreign key (tenant_id, billing_address_id) references addresses (tenant_id, id) on delete set null'
        );

        DB::statement(
            'alter table customer_billing_profiles add constraint billing_profiles_tax_identity_same_tenant
             foreign key (tenant_id, tax_identity_id) references tax_identities (tenant_id, id) on delete set null'
        );

        foreach (['customers', 'addresses', 'tax_identities', 'customer_billing_profiles'] as $table) {
            TenantPolicy::apply($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_billing_profiles');
        Schema::dropIfExists('tax_identities');
        Schema::dropIfExists('addresses');
        Schema::dropIfExists('customers');
    }
};
