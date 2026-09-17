<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Which stored card is the newest, answerably.
 *
 * `created_at` cannot answer it. `timestampsTz()` means precision zero, so two
 * cards stored in the same second are tied — and even at microsecond precision
 * a frozen clock, or two inserts inside one request, ties them again. The id is
 * no help either: `Str::uuid()` is random, so ordering by it is deterministic
 * and meaningless.
 *
 * That matters because dunning asks this question before every scheduled
 * attempt. A tie means the retry can go to the card the customer replaced,
 * while the one they just added sits unused — and the customer sees a failed
 * payment they thought they had fixed.
 *
 * A monotonic sequence, the same answer `fx_rates` already uses for the same
 * class of problem: the order rows were written in is a fact the database
 * knows, and nothing else here does.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create sequence payment_methods_sequence_seq as bigint');
        DB::statement(
            'alter table payment_methods add column sequence bigint not null
             default nextval(\'payment_methods_sequence_seq\')'
        );
        DB::statement('alter sequence payment_methods_sequence_seq owned by payment_methods.sequence');
        DB::statement('alter table payment_methods add constraint payment_methods_sequence_unique unique (sequence)');

        $role = (string) Config::get('ventpay.tenancy.app_role');

        // The application role inserts these rows, so it needs the sequence.
        DB::statement("grant usage, select on sequence payment_methods_sequence_seq to {$role}");
    }

    public function down(): void
    {
        DB::statement('alter table payment_methods drop constraint if exists payment_methods_sequence_unique');
        DB::statement('alter table payment_methods drop column if exists sequence');
        DB::statement('drop sequence if exists payment_methods_sequence_seq');
    }
};
