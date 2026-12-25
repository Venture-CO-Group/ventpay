<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M7.7 review: the public document page must never contradict the fiscal PDF.
 *
 * The issuer's name and the payment due date are facts of the moment the
 * invoice went out; today's issuer config and today's payment term are not. So
 * the issuance writes both onto the row it issues, and the page reads them
 * from there. Additive and nullable: a row issued before this column existed
 * simply carries none, and the page then shows neither — it never falls back
 * to the current values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->string('issuer_name', 200)->nullable();
            $table->date('due_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->dropColumn(['issuer_name', 'due_on']);
        });
    }
};
