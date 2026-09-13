<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A dispute is for an amount that was actually paid.
 *
 * The positive check the payments and refunds tables have, which disputes were
 * missing — and the amount here is not decoration: a lost dispute's figure is
 * what the ledger reverses and what the fee is charged against. Measured
 * before this: a 999 999 999 EUR dispute recorded against a 31 000 HUF
 * payment, and that number in the event the ledger reads.
 *
 * The currency and the ceiling are checked in the application, where the
 * payment row is at hand; this is the floor under both.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'alter table disputes add constraint disputes_amount_positive check (amount_minor > 0)'
        );
    }

    public function down(): void
    {
        DB::statement('alter table disputes drop constraint if exists disputes_amount_positive');
    }
};
