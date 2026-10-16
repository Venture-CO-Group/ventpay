<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lists' memory (UI v2 U5): saved views and queued exports.
 *
 * `admin_saved_views` belongs to ONE administrator, keyed by their ventSSO
 * subject, inside one tenant and one world. The row holds the filter's
 * parameters (an allow-listed key/value map, re-validated on the way in and
 * again on the way out) and a name. The name is free text the administrator
 * chose for themselves; it is never written to the audit trail.
 *
 * `admin_exports` is a file waiting to be fetched, or a promise of one. It
 * names no card, no raw address and no provider reference: the file is built
 * from the same Domain reads the list uses. The path is on the local disk
 * (`TODO ventVault`), the row says who asked and until when the link works.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_saved_views', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('admin_subject', 255);
            $table->string('list', 24);
            $table->string('name', 80);
            $table->jsonb('params');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'admin_subject', 'list', 'name'], 'admin_saved_views_name_unique');
            $table->index(['tenant_id', 'livemode', 'admin_subject', 'list']);
        });

        TenantPolicy::apply('admin_saved_views');
        ModePolicy::apply('admin_saved_views');

        Schema::create('admin_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('admin_subject', 255);
            $table->string('list', 24);
            $table->string('format', 8);
            $table->jsonb('params');
            $table->string('locale', 8);
            $table->string('status', 12);
            $table->unsignedInteger('row_count')->nullable();
            $table->string('path')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'livemode', 'admin_subject', 'created_at']);
        });

        DB::statement(
            "alter table admin_exports add constraint admin_exports_status_valid check (status in ('queued', 'ready', 'failed'))"
        );

        TenantPolicy::apply('admin_exports');
        ModePolicy::apply('admin_exports');
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_exports');
        Schema::dropIfExists('admin_saved_views');
    }
};
