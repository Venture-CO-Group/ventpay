<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A second reference on a gateway event, for ROUTING only (HUMAN-QUEUE #28).
 *
 * A dispute event names a `dp_…` we have never seen, so the object reference
 * cannot say whose it is. The provider puts the disputed payment's own
 * reference beside it, and that one we know — it finds the tenant, nothing
 * more. What the dispute IS comes from asking the provider, as for every
 * other event (the fourth prohibition).
 *
 * Nullable, and filled only where an adapter has a hint to give. The table is
 * append-only by grant; adding a column changes no row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gateway_events', function (Blueprint $table): void {
            $table->string('related_reference', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gateway_events', function (Blueprint $table): void {
            $table->dropColumn('related_reference');
        });
    }
};
