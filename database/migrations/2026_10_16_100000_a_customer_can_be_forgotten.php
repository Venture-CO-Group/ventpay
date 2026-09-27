<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a customer was forgotten (M6.6, HUMAN-QUEUE #10, #15, #53).
 *
 * The model decided on 2026-09-19: anonymise the person, keep the documents.
 * The row stays — billing documents, payments and dunning processes point at
 * it with RESTRICT, and eight years of accounting retention want them to —
 * but it stops naming anybody. This column is what says so, and what refuses
 * new personal data being written onto a row that was emptied on request.
 *
 * Additive and nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->timestampTz('forgotten_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn('forgotten_at');
        });
    }
};
