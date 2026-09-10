<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A person's membership of one tenant. The ventSSO subject is the only
 * identity reference; there is no local credential of any kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('sso_sub');
            $table->string('email')->nullable();
            $table->string('name')->nullable();
            $table->jsonb('roles')->default('[]');
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'sso_sub']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_members');
    }
};
