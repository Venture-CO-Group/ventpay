<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The buyer an invoice was made out to, kept with the invoices (M6.6a).
 *
 * A fiscal document was built from the customer's LIVE record, and nothing
 * kept who it was made out to. Forgetting a customer then made every later
 * correction of their invoices impossible — a credit note, a reversal after
 * a chargeback, a retried issuance — and the buyer's name and address on an
 * invoice is exactly the data the accounting retention requires kept for
 * eight years (GDPR art. 17(3)(b); second reviewer, PR #65).
 *
 * One row per customer, written just before the customer is forgotten, read
 * only when the live record is gone. Pruned with the invoices it serves
 * (`ventpay:prune-fiscal`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_buyers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('customer_id');
            $table->string('name');
            $table->char('country', 2);
            $table->string('postal_code');
            $table->string('city');
            $table->string('street');
            $table->string('tax_number')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'customer_id']);
        });

        DB::statement(
            'alter table fiscal_buyers add constraint fiscal_buyers_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete restrict'
        );

        // Written once and read; nothing edits a buyer an invoice was made out
        // to. The owner connection prunes it.
        TenantPolicy::apply('fiscal_buyers', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_buyers');
    }
};
