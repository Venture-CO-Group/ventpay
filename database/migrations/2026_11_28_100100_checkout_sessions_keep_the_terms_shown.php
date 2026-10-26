<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the hosted page actually showed, kept on the checkout when it starts
 * (security review, v1.19.0): the terms version and the consent text the
 * customer saw. Tenant terms can change while a page is open (up to a day),
 * and the mandate and the audit must quote the page, not today's settings.
 * Null on rows from before: those fall back to the settings, as they did.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->string('terms_version', 32)->nullable();
            $table->string('mandate_text_version', 40)->nullable();
            $table->text('mandate_text')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->dropColumn(['terms_version', 'mandate_text_version', 'mandate_text']);
        });
    }
};
