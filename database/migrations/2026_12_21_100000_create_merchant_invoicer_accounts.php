<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Connect V7a (ADR 0012 8., HUMAN-QUEUE #155 (a)): a merchant's OWN invoicer
 * account — a separate concept from the tenant's one invoicer
 * (`invoicer_accounts`).
 *
 * One row per merchant and world. The agent key is held only as
 * `key_ciphertext`: the framework Encrypter (AES-256-GCM) under
 * `VENTPAY_MERCHANT_SECRETS_KEY`, its plaintext bound to the tenant, the
 * world, the merchant and the purpose (`MerchantSecretBox`). `key_id` names the
 * key that sealed it, so a rotation knows what to re-seal; `key_hint` is the
 * key's last four characters, for a person to recognise it — never more.
 *
 * Expand-only: a new table, nothing existing changes. Deleting the row is the
 * deletion of the key (the backups keep it until they expire: ADR 0012 14. (f)).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchant_invoicer_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->string('provider', 32);
            $table->text('key_ciphertext');
            $table->char('key_id', 16);
            $table->string('key_hint', 4);
            $table->timestampTz('key_set_at');
            // language, send_email, invoice_prefix, block_name — nothing secret.
            $table->jsonb('settings');
            $table->string('vat_status', 20);
            $table->string('default_vat_rate_code', 20)->nullable();
            $table->string('status', 20);
            $table->timestampTz('last_tested_at')->nullable();
            $table->timestampTz('last_success_at')->nullable();
            $table->string('last_error_code', 40)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'merchant_id']);
            $table->index('key_id');
        });

        DB::statement('alter table merchant_invoicer_accounts add constraint merchant_invoicer_accounts_merchant_id_same_mode
            foreign key (tenant_id, livemode, merchant_id) references merchants (tenant_id, livemode, id) on delete cascade');

        $checks = [
            'provider' => "provider in ('szamlazz')",
            'status' => "status in ('configured','verified','not_checked','failing')",
            'vat_status' => "vat_status in ('subject_exempt','vat_registered')",
            // ADR 0012 8. (b): no rate for a subject-exempt merchant, one for a VAT-registered one.
            'vat_rate' => "(vat_status = 'subject_exempt') = (default_vat_rate_code is null)",
            'error_code' => "last_error_code is null or last_error_code in ('invoicer_not_configured','invoicer_key_invalid','invoicer_agent_api_not_in_plan','invoicer_rejected','invoicer_unavailable')",
            // A failing account says why; a verified one has no error.
            'failing' => "(status = 'failing') = (last_error_code is not null)",
            'ciphertext' => "key_ciphertext like 'vpms1.%'",
            'key_id' => "key_id ~ '^[0-9a-f]{16}$'",
            'settings' => "jsonb_typeof(settings) = 'object'",
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("alter table merchant_invoicer_accounts add constraint merchant_invoicer_accounts_{$name}_check check ({$expression})");
        }

        TenantPolicy::apply('merchant_invoicer_accounts', ['select', 'insert', 'update', 'delete']);
        ModePolicy::apply('merchant_invoicer_accounts');
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_invoicer_accounts');
    }
};
