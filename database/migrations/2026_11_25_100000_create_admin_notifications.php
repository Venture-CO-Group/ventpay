<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The operator's bell (UI v2 U3): what the outbox alarms used to say only in
 * the log, said where an administrator looks.
 *
 * NO FREE TEXT. A row carries the alarm's `kind` (an outbox event name) and the
 * outbox event it came from; the words are the screen's, in the viewer's
 * language. One row per alarm event — the unique index is what makes a
 * repeated delivery notify once.
 *
 * `read_at` is shared by the tenant's administrators: the bell says whether
 * the question was seen, not by whom. Who marked it is in the audit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('kind', 64);
            $table->uuid('source_id')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'livemode', 'created_at']);
        });

        DB::statement('create unique index admin_notifications_source_unique
            on admin_notifications (tenant_id, livemode, kind, source_id) where source_id is not null');

        TenantPolicy::apply('admin_notifications', ['select', 'insert', 'update']);
        ModePolicy::apply('admin_notifications');
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_notifications');
    }
};
