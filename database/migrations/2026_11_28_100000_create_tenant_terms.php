<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tenant's own Terms of Service on the hosted checkout (owner decision D5,
 * 2026-10-26): the address, its version and, optionally, the acceptance
 * sentence — each family app sells under its own ÁSZF, not ventPay's. No row:
 * the deployment-wide `VENTPAY_TERMS_URL` applies, as before.
 *
 * A table of its own rather than columns on `tenants`: the runtime role has
 * only select and insert there (no row level security on that table to keep
 * one tenant from rewriting another), while this one is tenant-scoped under
 * FORCEd row level security like every other. The same in both worlds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_terms', function (Blueprint $table): void {
            $table->foreignUuid('tenant_id')->primary()->constrained('tenants')->cascadeOnDelete();
            $table->string('url', 2048);
            $table->string('version', 32);
            // Null: the default Hungarian sentence (config ventpay.payments.terms.tenant_acceptance_text).
            $table->string('acceptance_text', 1000)->nullable();
            $table->timestampsTz();
        });

        // https only, and nothing that would break out of the markdown link the
        // acceptance sentence puts it in (`[…](:url)`).
        DB::statement("alter table tenant_terms add constraint tenant_terms_url_check check (url like 'https://%' and url !~ '[][()<>[:space:]]')");
        DB::statement("alter table tenant_terms add constraint tenant_terms_version_check check (version ~ '^[0-9A-Za-z._-]{1,32}\$')");
        DB::statement("alter table tenant_terms add constraint tenant_terms_text_check check (acceptance_text is null or position(':url' in acceptance_text) > 0)");

        TenantPolicy::apply('tenant_terms', ['select', 'insert', 'update', 'delete']);
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_terms');
    }
};
