<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The columns webhook processing looks up by.
 *
 * Every inbound event now resolves an object through one of these, so from
 * M2.3 they are on the money path rather than on a reporting one. Unindexed
 * they are a sequential scan per event, which is invisible today and a
 * sequential scan over a year of payments in a year.
 *
 * `payment_attempts.gateway_reference` is the one that matters most: it is how
 * an event about a superseded intent finds its way home, and that lookup is
 * the difference between recording a double charge and logging an unknown
 * object.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table): void {
            $table->index(['tenant_id', 'gateway_reference']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['tenant_id', 'gateway_reference']);
        });

        Schema::table('refunds', function (Blueprint $table): void {
            $table->index(['tenant_id', 'gateway_reference']);
        });

        Schema::table('disputes', function (Blueprint $table): void {
            $table->index(['tenant_id', 'gateway_reference']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'gateway_reference']);
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'gateway_reference']);
        });

        Schema::table('refunds', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'gateway_reference']);
        });

        Schema::table('disputes', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'gateway_reference']);
        });
    }
};
