<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The refund's idempotency key, stored like the attempt's.
 *
 * Specifikáció 12.4 asks for a key derived from the internal operation and
 * kept on the row. A refund built its key from a fresh uuid, which is a random
 * number wearing a key's name: two calls for the same refund sent two
 * different keys, and the provider — asked twice — gives the money back twice.
 *
 * The ordinal is what makes the key derivable again after a crash: the second
 * refund on a payment is always `refund:{payment}:2`, whether it is being made
 * for the first time or retried.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table): void {
            $table->unsignedSmallInteger('ordinal')->default(1);
            $table->string('idempotency_key', 120)->nullable();
        });

        Schema::table('refunds', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'payment_id', 'ordinal']);
            // The same guarantee the attempts have: one operation, one row,
            // whatever the caller believes.
            $table->unique(['tenant_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'payment_id', 'ordinal']);
            $table->dropUnique(['tenant_id', 'idempotency_key']);
            $table->dropColumn(['ordinal', 'idempotency_key']);
        });
    }
};
