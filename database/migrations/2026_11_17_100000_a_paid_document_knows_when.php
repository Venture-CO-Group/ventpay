<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a billing document was paid (HUMAN-QUEUE #88).
 *
 * A token lot's lifetime runs from the payment, and the cycle's self-healing
 * credit looks back from it. Neither had the moment: the listener used the
 * relay event's time and the self-healing step the credit's own, so a credit
 * made late gave the lot up to a month more life, and a paid order outside the
 * 30-day look-back (read from `updated_at`) dropped out with nobody told.
 *
 * Nullable and not backfilled: a backfill would be an UPDATE of every paid row
 * as the owner, under FORCE ROW LEVEL SECURITY, which sees no rows without a
 * tenant bound (the production lesson of v1.6.0). Readers fall back to
 * `updated_at` for the rows written before this — the reading they had.
 *
 * The freeze trigger learns the column: `paid_at` is written once, on the
 * `open → paid` transition, like `paid_minor` — the trigger of
 * `2026_10_23_100000`, frozen here as text, with that one addition.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->timestampTz('paid_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billing_document_frozen()
            returns trigger
            language plpgsql
            as $$
            declare
                movable constant text[] := array[
                    'status',
                    'voided_at',
                    'written_off_at',
                    'updated_at',
                    'credited_total_minor',
                    'credited_tax_minor',
                    'vat_reversed_at',
                    'billing_run_id',
                    'paid_minor',
                    'paid_at'
                ];
            begin
                if new.status is distinct from old.status then
                    if not (
                        (old.status = 'draft' and new.status in ('open', 'void'))
                        or (old.status = 'open' and new.status in ('paid', 'void', 'uncollectible', 'credited'))
                    ) then
                        raise exception
                            'A billing document cannot go from % to %.', old.status, new.status
                            using errcode = 'restrict_violation';
                    end if;
                end if;

                if new.voided_at is distinct from old.voided_at and old.voided_at is not null then
                    raise exception
                        'Billing document % has already been voided.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.written_off_at is distinct from old.written_off_at and old.written_off_at is not null then
                    raise exception
                        'Billing document % has already been written off.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.vat_reversed_at is distinct from old.vat_reversed_at and old.vat_reversed_at is not null then
                    raise exception
                        'The VAT on billing document % has already been reversed.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- What was paid only grows, and only when an open document is
                -- paid: a credit note's split is read from it.
                if new.paid_minor < old.paid_minor then
                    raise exception
                        'What was paid on billing document % cannot go down.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.paid_minor is distinct from old.paid_minor
                    and not (old.status = 'open' and new.status = 'paid')
                then
                    raise exception
                        'What was paid on billing document % moves only when it is paid.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- And WHEN it was paid (#88): written once, on that same
                -- transition, never moved afterwards.
                if new.paid_at is distinct from old.paid_at
                    and not (old.status = 'open' and new.status = 'paid' and old.paid_at is null)
                then
                    raise exception
                        'When billing document % was paid is written once, when it is paid.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if old.status = 'draft' then
                    return new;
                end if;

                if new.billing_run_id is distinct from old.billing_run_id
                    and new.billing_run_id is not null
                then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                if to_jsonb(new) - movable is distinct from to_jsonb(old) - movable then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;
        SQL);
    }

    public function down(): void
    {
        // The 2026_10_23 trigger first: it does not know the column, and with
        // the column gone it would no longer need to.
        $previous = require __DIR__.'/2026_10_23_100000_a_billing_document_records_what_was_paid.php';
        (new ReflectionMethod($previous, 'freeze'))->invoke($previous, ['paid', 'void', 'uncollectible', 'credited'], true);

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn('paid_at');
        });
    }
};
