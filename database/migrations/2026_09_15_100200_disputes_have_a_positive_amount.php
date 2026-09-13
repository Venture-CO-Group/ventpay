<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A dispute is for a positive amount.
 *
 * The check the payments and refunds tables have, which disputes were missing
 * — and the amount is not decoration: a lost dispute's figure is what the
 * ledger reverses and what the fee is charged against.
 *
 * Only positivity, deliberately. A dispute larger than the payment is refused
 * by nothing: it is a card network telling us what it has already done, and
 * rejecting it would fail the webhook processor for ever while the deadline to
 * answer runs out — which loses the dispute automatically. The application
 * raises `dispute.exceeds_payment` instead (HUMAN-QUEUE #26). The currency is
 * checked there too, where the payment row is at hand.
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
