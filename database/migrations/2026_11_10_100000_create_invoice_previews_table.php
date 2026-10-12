<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the Null invoicer would have issued (deploy-test-mode): in test mode no
 * invoice reaches Számlázz.hu, and this is where the would-be document can be
 * checked — issuer, VAT treatment, amounts in minor units.
 *
 * NOT A FISCAL RECORD. `fiscal_documents` stays the record of what was asked
 * for; this is the preview of the request body. No buyer name or address is
 * stored (country and whether a tax number was present only); the reference,
 * amounts and dates still lead back to a customer through `fiscal_documents`,
 * so the rows are pseudonymous and end after 90 days
 * (`ventpay:prune-invoice-previews`).
 *
 * Append-only by grant: the application role may select and insert.
 * Expand-only: a new table, nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_previews', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('external_id', 64);
            // The Null invoicer's own NULL-INV-… label, never a fiscal serial number.
            $table->string('null_label', 64);
            $table->string('kind', 32);
            $table->string('document_reference', 191);
            $table->jsonb('payload');
            $table->timestampTz('created_at');

            $table->unique(['tenant_id', 'kind', 'external_id']);
            $table->index(['tenant_id', 'created_at']);
        });

        TenantPolicy::apply('invoice_previews', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_previews');
    }
};
