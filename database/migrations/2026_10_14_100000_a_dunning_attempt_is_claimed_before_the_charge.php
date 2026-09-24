<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A dunning attempt is claimed BEFORE the card is asked.
 *
 * Until now the only guard against two passes charging the same process was
 * after the charge — a unique index on the attempt row, then a row lock. Both
 * decide who RECORDS the attempt; neither stops the second pass from asking
 * the card first. The scheduler keeps passes apart for thirty minutes, and a
 * longer pass, or a manual `--tenant` run, overlaps.
 *
 * The claim is a lease: who took it (`attempt_claimed_at`) and for which due
 * moment (`attempt_claimed_for`). A pass that dies between the provider call
 * and recording it leaves the claim behind; once the lease runs out the next
 * pass knows an attempt for that moment MAY have happened, and asks Payments
 * before asking the card again.
 *
 * Additive and nullable: nothing existing changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dunning_processes', function (Blueprint $table): void {
            $table->timestampTz('attempt_claimed_at')->nullable();
            $table->timestampTz('attempt_claimed_for')->nullable();
            // Where an unbroken chain of claims began: the FIRST pass that
            // claimed and never recorded. A takeover moves `attempt_claimed_*`
            // to itself but carries these over — otherwise two recording
            // failures in a row would move "since when" past the dead pass's
            // payment, and the card would be asked again.
            $table->timestampTz('attempt_claim_origin_at')->nullable();
            $table->timestampTz('attempt_claim_origin_for')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dunning_processes', function (Blueprint $table): void {
            $table->dropColumn(['attempt_claimed_at', 'attempt_claimed_for', 'attempt_claim_origin_at', 'attempt_claim_origin_for']);
        });
    }
};
