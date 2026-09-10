<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A family application allowed to call ventPay for one tenant. The credential
 * itself lives in ventSSO — this row records only the permitted scopes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_clients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('client_id');
            $table->string('name');
            $table->jsonb('scopes')->default('[]');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'client_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_clients');
    }
};
