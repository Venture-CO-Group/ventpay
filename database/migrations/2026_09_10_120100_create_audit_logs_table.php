<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every domain write, with who did it and what changed.
 *
 * Append-only by grant, not by application logic: the role may INSERT and
 * SELECT and nothing else, so a bug, a console command or a compromised
 * request cannot rewrite history. The country code is stored, never the IP —
 * CLAUDE.md 4.12.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('actor_type');
            $table->string('actor_id')->nullable();
            $table->string('action');
            $table->string('resource_type');
            $table->string('resource_id')->nullable();
            $table->jsonb('changes')->nullable();
            $table->char('actor_country', 2)->nullable();
            $table->uuid('trace_id')->nullable();
            $table->timestampTz('created_at');

            $table->index(['tenant_id', 'resource_type', 'resource_id']);
            $table->index(['tenant_id', 'created_at']);
        });

        TenantPolicy::apply('audit_logs', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
