<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * U8: the outcome of the owner's "connection test", kept on the account row.
 *
 * Expand only. `verified_at` (gateway) keeps its meaning — the last time the
 * provider ANSWERED — and moves only on success; `last_checked_at` is the
 * last attempt whatever came of it, and `last_check_outcome` is a code from
 * `ConnectionOutcome`, never a provider message.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gateway_accounts', function (Blueprint $table): void {
            $table->timestampTz('last_checked_at')->nullable();
            $table->string('last_check_outcome', 24)->nullable();
        });

        Schema::table('invoicer_accounts', function (Blueprint $table): void {
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('last_checked_at')->nullable();
            $table->string('last_check_outcome', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoicer_accounts', function (Blueprint $table): void {
            $table->dropColumn(['verified_at', 'last_checked_at', 'last_check_outcome']);
        });

        Schema::table('gateway_accounts', function (Blueprint $table): void {
            $table->dropColumn(['last_checked_at', 'last_check_outcome']);
        });
    }
};
