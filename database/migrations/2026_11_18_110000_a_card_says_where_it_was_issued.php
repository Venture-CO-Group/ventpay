<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The country the card was issued in (HUMAN-QUEUE #107 (a)): a piece of
 * location evidence a VPN cannot fake as easily as the request's IP. A
 * country code, read from the provider's answer about the card — not card
 * data (no PAN, no expiry), and the twelfth prohibition is about IPs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->char('card_country', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->dropColumn('card_country');
        });
    }
};
