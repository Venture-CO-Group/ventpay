<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M7.7 (ADR 0007): the public document page, `/p/invoice/{token}`.
 *
 * `document_links` is per world. One row per link: bound to a billing
 * document (and, for the withdrawal on GDPR erasure, to its customer), valid
 * 90 days from its issue (owner decision D13), revocable. Only the token's
 * SHA-256 is here; the token itself is handed out once. One live link per
 * document, held by a partial unique index; a new one revokes the old.
 *
 * Expand-only: one new table, one more token kind.
 */
return new class extends Migration
{
    private const KINDS_BEFORE = ['merchant_payment_link', 'merchant_onboarding', 'merchant_onboarding_refresh', 'cancellation', 'card_update'];

    public function up(): void
    {
        Schema::create('document_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('billing_document_id');
            $table->uuid('customer_id');
            $table->char('token_hash', 64)->unique();
            $table->string('origin', 16);
            $table->string('locale', 8)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            // Who withdrew it, as `type:id`, and the code why (never free text).
            $table->string('revoked_by_sub', 191)->nullable();
            $table->string('revoke_reason', 32)->nullable();
            $table->string('created_by', 191)->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestampTz('last_opened_at')->nullable();
            // The caller's Idempotency-Key, hashed with the caller.
            $table->char('request_key', 64)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->unique(['tenant_id', 'livemode', 'request_key']);
            $table->index(['tenant_id', 'livemode', 'customer_id']);
        });

        // ADR 0007: one live link per document. "Live" here means not
        // revoked: an expired one is replaced (and so revoked) by the next issue.
        DB::statement('create unique index document_links_one_active on document_links
            (tenant_id, livemode, billing_document_id) where revoked_at is null');

        DB::statement('alter table document_links add constraint document_links_document_fk
            foreign key (tenant_id, billing_document_id) references billing_documents (tenant_id, id) on delete cascade');
        DB::statement('alter table document_links add constraint document_links_customer_fk
            foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete cascade');

        $checks = [
            'origin' => "origin in ('api','admin')",
            'token_hash' => "token_hash ~ '^[0-9a-f]{64}\$'",
            'request_key' => "request_key is null or request_key ~ '^[0-9a-f]{64}\$'",
            'revoked' => '(revoked_at is null) = (revoke_reason is null)',
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("alter table document_links add constraint document_links_{$name}_check check ({$expression})");
        }

        TenantPolicy::apply('document_links', ['select', 'insert', 'update']);
        ModePolicy::apply('document_links');

        $this->kinds([...self::KINDS_BEFORE, 'document']);
    }

    public function down(): void
    {
        DB::statement("delete from public_link_routes where kind = 'document'");
        $this->kinds(self::KINDS_BEFORE);

        Schema::dropIfExists('document_links');
    }

    /** @param  list<string>  $kinds */
    private function kinds(array $kinds): void
    {
        $list = implode(',', array_map(fn (string $k): string => "'{$k}'", $kinds));

        DB::statement('alter table public_link_routes drop constraint if exists public_link_routes_kind_check');
        DB::statement("alter table public_link_routes add constraint public_link_routes_kind_check check (kind in ({$list}))");
    }
};
