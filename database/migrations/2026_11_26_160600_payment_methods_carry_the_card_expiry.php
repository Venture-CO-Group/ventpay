<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The card's expiry month and year (UI v2 D1, owner decision 2026-10-14).
 *
 * Stored beside the brand and the last four — what a person recognises a
 * card by, and not a card number: SAQ-A is unchanged. Read ONLY from the
 * provider's queried-back object (the expanded setup intent), never from an
 * inbound webhook payload, and never written to a log, an error message, the
 * audit trail or ventPay's own outbound events.
 *
 * Expand-only: two nullable columns. Every existing row stays valid with no
 * expiry — the screen says "unknown", not a guess.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->smallInteger('exp_month')->nullable();
            $table->smallInteger('exp_year')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->dropColumn(['exp_month', 'exp_year']);
        });
    }
};
