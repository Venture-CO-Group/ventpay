<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        // The shape in the database too, not only in the one writer.
        DB::statement("alter table payment_methods add constraint payment_methods_card_country_shape
            check (card_country is null or card_country ~ '^[A-Z]{2}$')");
    }

    public function down(): void
    {
        DB::statement('alter table payment_methods drop constraint if exists payment_methods_card_country_shape');

        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->dropColumn('card_country');
        });
    }
};
