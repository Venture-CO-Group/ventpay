<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which tenant a provider reference belongs to (HUMAN-QUEUE #23).
 *
 * A verified webhook says `pi_3Q...` and nothing else. Finding the payment
 * behind it means searching every tenant's `payments` — which is exactly what
 * row level security forbids, and rightly: the processor has no tenant bound,
 * so there is no session variable for a policy to match, and the query comes
 * back empty for the owner too because FORCE RLS binds the owner as well.
 *
 * So the lookup gets its own table, deliberately outside the tenancy boundary,
 * holding the least that can answer the question: an opaque provider
 * reference, what kind of object it is, and a tenant id. No amounts, no
 * customer, no payload. Reading the whole table tells you how many objects
 * each tenant has at the provider and nothing else about them.
 *
 * Written when we create the object, which is the only moment we know both
 * halves. A reference never changes owner, so there is no UPDATE grant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_object_owners', function (Blueprint $table): void {
            $table->string('provider', 32);
            $table->string('object_reference', 128);
            // What the processor should ask the provider about — the
            // reference alone does not say, and parsing the prefix would be
            // reading a provider's naming convention as a contract.
            //
            // It is also how a reconciliation decides whose a movement is: one
            // provider account serves every tenant (HUMAN-QUEUE #22), so the
            // provider's own ledger is the whole platform's, and this table is
            // the only thing that can say which row of it belongs to whom.
            $table->string('object_kind', 20);
            $table->uuid('tenant_id');
            $table->timestampTz('created_at');

            $table->primary(['provider', 'object_reference']);
            // Cascading, like every other tenant-bearing table. Without it a
            // tenant with a single PSP object cannot be deleted at all
            // (SQLSTATE 23503) and the application role cannot clear the rows
            // either — the offboarding path would stop here, on a table whose
            // whole content is a reference and an id.
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        DB::statement(
            "alter table gateway_object_owners add constraint gateway_object_owners_kind_known
             check (object_kind in ('payment_intent', 'refund', 'dispute'))"
        );

        $role = (string) Config::get('ventpay.tenancy.app_role');

        // No UPDATE and no DELETE: a reference belongs to the tenant that
        // created it, for as long as the provider remembers it. An UPDATE
        // grant here would be a grant to re-point another tenant's payment.
        DB::statement("grant select, insert on gateway_object_owners to {$role}");
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_object_owners');
    }
};
