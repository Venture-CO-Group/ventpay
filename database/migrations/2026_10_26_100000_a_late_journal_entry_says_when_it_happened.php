<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An entry that arrived after its month closed (HUMAN-QUEUE #70 a, owner
 * decision of 2026-09-28).
 *
 * It is booked into the FIRST OPEN month, never into the closed one — a close
 * is a statement that the month's figures are final — and it says when it
 * actually happened. Null on every entry booked in its own month; set, it is
 * the flag and the reference at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->timestampTz('booked_late_from')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->dropColumn('booked_late_from');
        });
    }
};
