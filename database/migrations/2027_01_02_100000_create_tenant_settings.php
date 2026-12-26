<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-tenant switches (HUMAN-QUEUE #178 (e), owner decision 2026-12-26). The
 * first is `fx_fallback_enabled`: may the price resolution derive a price from
 * the base currency by the MNB rate when the plan has none in the requested
 * currency (specifikáció 7.4, ADR 0008 4.).
 *
 * A table of its own rather than a column on `tenants`, for the reason
 * `tenant_terms` gave: the runtime role has only select and insert on
 * `tenants`, while this one is tenant-scoped under FORCEd row level security
 * like every other. No row reads as the default — off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_settings', function (Blueprint $table): void {
            $table->foreignUuid('tenant_id')->primary()->constrained('tenants')->cascadeOnDelete();
            $table->boolean('fx_fallback_enabled')->default(false);
            $table->timestampsTz();
        });

        TenantPolicy::apply('tenant_settings', ['select', 'insert', 'update']);
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_settings');
    }
};
