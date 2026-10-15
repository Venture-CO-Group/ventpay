<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The developer log (UI v2, U12): one redacted line per `/v1` request a
 * tenant's service clients made, kept 30 days.
 *
 * What a line holds is decided by `ApiLogRedaction`, not by this table: the
 * bodies arrive already stripped of card data, PSP fields and anything
 * secret-shaped. There is NO ip column — a country code at most, the same
 * rule as the audit trail (the twelfth prohibition).
 *
 * Insert and select only: the request path never updates or deletes a line.
 * The 30-day prune runs as the owner (`ventpay:prune-kernel`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_request_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('request_id', 64);
            $table->string('client_id', 64)->nullable();
            $table->string('method', 10);
            $table->string('path', 255);
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('latency_ms');
            $table->string('idempotency_key', 255)->nullable();
            $table->char('country', 2)->nullable();
            $table->text('request_body')->nullable();
            $table->text('response_body')->nullable();
            $table->timestampTz('created_at');

            $table->index(['tenant_id', 'livemode', 'created_at']);
            $table->index('created_at');
        });

        TenantPolicy::apply('api_request_logs', ['select', 'insert']);
        ModePolicy::apply('api_request_logs');
    }

    public function down(): void
    {
        Schema::dropIfExists('api_request_logs');
    }
};
