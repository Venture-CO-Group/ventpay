<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What was paid on a document, as an amount (HUMAN-QUEUE #63).
 *
 * A credit note splits between two counter-accounts: the part that releases
 * the receivable (1200) and the part that becomes money to give back (2400).
 * The split was derived from the STATUS — `paid` meant all of it back, any
 * other status all of it released. Right while a document is only ever paid
 * in full, and silently wrong the day one is part paid: a settled claim
 * released a second time, a refund nobody owes.
 *
 * So the document carries what was paid, and the split is read from it: what
 * is still unpaid is released first, the rest is owed back.
 *
 * BACKFILLED EXACTLY, not estimated. On a paid document, every credit note
 * issued before the payment released the receivable and every one after it
 * is owed back — so what was paid is the total less what was released.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->bigInteger('paid_minor')->default(0);
        });

        // The trigger first: the backfill moves a column the old function has
        // never heard of, and on a paid document it would refuse it.
        $this->freeze(['paid', 'void', 'uncollectible', 'credited'], true);

        DB::statement(
            "update billing_documents d
                set paid_minor = d.total_minor - coalesce((
                    select sum(c.receivable_relief_minor)
                      from billing_document_credits c
                     where c.billing_document_id = d.id
                ), 0)
              where d.status = 'paid'"
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_paid_within_total
             check (paid_minor >= 0 and paid_minor <= total_minor)'
        );
    }

    public function down(): void
    {
        DB::statement('alter table billing_documents drop constraint billing_documents_paid_within_total');

        $this->freeze(['paid', 'void', 'uncollectible', 'credited'], false);

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn('paid_minor');
        });
    }

    /**
     * The freeze trigger of 2026_10_22, with `paid_minor` movable — upward
     * only — in up, and exactly as before in down.
     *
     * @param  list<string>  $fromOpen
     */
    private function freeze(array $fromOpen, bool $paidMinor): void
    {
        foreach ($fromOpen as $status) {
            if (preg_match('/^[a-z_]+$/', $status) !== 1) {
                throw new RuntimeException("Refusing to build the freeze trigger from '{$status}'.");
            }
        }

        $open = "'".implode("', '", $fromOpen)."'";
        $movable = $paidMinor ? ",\n                    'paid_minor'" : '';
        $paidOnce = $paidMinor ? <<<'SQL'

                -- What was paid only grows: a payment that has happened does
                -- not un-happen, and a credit note's split is read from it.
                if new.paid_minor < old.paid_minor then
                    raise exception
                        'What was paid on billing document % cannot go down.', old.id
                        using errcode = 'restrict_violation';
                end if;
            SQL : '';

        DB::unprepared(<<<SQL
            create or replace function ventpay_billing_document_frozen()
            returns trigger
            language plpgsql
            as \$\$
            declare
                movable constant text[] := array[
                    'status',
                    'voided_at',
                    'written_off_at',
                    'updated_at',
                    'credited_total_minor',
                    'credited_tax_minor',
                    'vat_reversed_at',
                    'billing_run_id'{$movable}
                ];
            begin
                if new.status is distinct from old.status then
                    if not (
                        (old.status = 'draft' and new.status in ('open', 'void'))
                        or (old.status = 'open' and new.status in ({$open}))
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

                {$paidOnce}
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
            \$\$;
        SQL);
    }
};
