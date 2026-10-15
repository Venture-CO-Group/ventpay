<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which customer notifications a tenant wants ventPay to send, per world
 * (UI v2, U10). One row per (tenant, world, event); no row means enabled —
 * what ventPay did before this table existed. The event is a catalogue key
 * (`NotificationCatalogue`), not a foreign key: the catalogue lives in code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_settings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('event', 64);
            $table->boolean('enabled');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'event']);
        });

        TenantPolicy::apply('notification_settings', ['select', 'insert', 'update']);
        ModePolicy::apply('notification_settings');
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_settings');
    }
};
