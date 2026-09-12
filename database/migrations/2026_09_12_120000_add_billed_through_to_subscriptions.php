<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How far a subscription has been invoiced.
 *
 * The billing run works in arrears: the document is raised for the period
 * that has closed. Which period is next was read from `current_period_end`
 * alone, and that answers a different question — "when does the customer's
 * entitlement run out" rather than "what have they been charged for". The two
 * come apart the moment a subscription ends, and every cancelled customer's
 * last served month fell through the gap: the run wrote the document and then
 * failed to roll a period that was not going to roll, taking the document
 * back with it — every hour, for ever.
 *
 * Recorded here rather than derived from `billing_documents`, because the
 * question "is anything owed for this subscription" is one the Subscriptions
 * module has to answer without reaching into Billing's tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestampTz('billed_through')->nullable();
        });

        // Nothing has been invoiced yet for anything that exists today: the
        // billing run is this packet.
        DB::statement(
            'create index subscriptions_billing_frontier
             on subscriptions (tenant_id, billed_through, current_period_end)'
        );

        // It only ever moves forward. Moving it back would re-open a period
        // for a second invoice, and the unique index on
        // (subscription_id, period_start) would then be the only thing
        // between a customer and being billed twice.
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billed_through_forward()
            returns trigger
            language plpgsql
            as $$
            begin
                if old.billed_through is not null
                    and (new.billed_through is null or new.billed_through < old.billed_through)
                then
                    raise exception
                        'Subscription % is billed through %, which cannot move back to %.',
                        old.id, old.billed_through, new.billed_through
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;
        SQL);

        DB::statement(
            'create trigger subscriptions_billed_through_forward
             before update on subscriptions
             for each row execute function ventpay_billed_through_forward()'
        );
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists subscriptions_billed_through_forward on subscriptions');
        DB::statement('drop function if exists ventpay_billed_through_forward()');
        DB::statement('drop index if exists subscriptions_billing_frontier');

        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('billed_through');
        });
    }
};
