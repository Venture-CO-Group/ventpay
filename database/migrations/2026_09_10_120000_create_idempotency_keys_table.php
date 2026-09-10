<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per state-changing operation, keyed by the caller's Idempotency-Key.
 *
 * The uniqueness is (tenant, key, endpoint): the same key on a different
 * endpoint is a different operation, and a key from another tenant is not this
 * tenant's business. The stored response is what a repeat returns, byte for
 * byte — that is the promise, and a cache without the row behind it cannot
 * keep it across processes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('idempotency_key');
            $table->string('endpoint');
            // The request fingerprint: the same key with a different body is a
            // conflict, never a silent overwrite.
            $table->char('request_hash', 64);
            $table->smallInteger('response_status')->nullable();
            // text, not jsonb: jsonb normalises whitespace and key order, and
            // the promise is that a repeat gets the same bytes. A stored
            // response is an opaque artefact, not a document to query.
            $table->text('response_body')->nullable();
            $table->timestampTz('locked_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'idempotency_key', 'endpoint']);
            $table->index('expires_at');
        });

        // No delete: an expired row is reused in place, so the application role
        // never needs permission to remove an audit-adjacent record.
        TenantPolicy::apply('idempotency_keys', ['select', 'insert', 'update']);
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
