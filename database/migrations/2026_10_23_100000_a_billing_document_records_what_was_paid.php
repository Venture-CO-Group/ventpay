<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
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

        $this->freeze(['paid', 'void', 'uncollectible', 'credited'], true);

        $this->backfill();

        DB::statement(
            'alter table billing_documents add constraint billing_documents_paid_within_total
             check (paid_minor >= 0 and paid_minor <= total_minor)'
        );
    }

    /**
     * The backfill, run where row level security cannot hide it.
     *
     * Both tables are under `force row level security`, which binds the owner
     * too, and a migration binds no tenant: a plain UPDATE touches NO row on
     * any deployment whose owner is not a superuser — silently, with every
     * paid document left at 0, and the next credit note releasing a settled
     * claim a second time. Dev and CI never show it (their owner has
     * BYPASSRLS), so FORCE is lifted for the length of the write, as
     * `2026_09_28_100000`'s count does, and the result is checked.
     *
     * The freeze trigger is disabled for the write: it lets `paid_minor` move
     * only with `open → paid`, and these documents are paid already.
     */
    private function backfill(): void
    {
        $tables = ['billing_documents', 'billing_document_credits'];

        foreach ($tables as $table) {
            try {
                DB::statement("alter table {$table} no force row level security");
            } catch (QueryException $exception) {
                throw new RuntimeException(
                    "Cannot backfill paid_minor: row level security hides part of {$table} from this role, "
                    .'so the update would silently touch nothing. Run this migration as the table owner. ('
                    .$exception->getMessage().')'
                );
            }
        }

        try {
            DB::statement('alter table billing_documents disable trigger billing_documents_frozen');

            try {
                DB::statement(
                    "update billing_documents d
                        set paid_minor = d.total_minor - coalesce((
                            select sum(c.receivable_relief_minor)
                              from billing_document_credits c
                             where c.billing_document_id = d.id
                        ), 0)
                      where d.status = 'paid'"
                );
            } finally {
                DB::statement('alter table billing_documents enable trigger billing_documents_frozen');
            }

            /** @var object{wrong: int} $check */
            $check = DB::selectOne(
                "select count(*) as wrong
                   from billing_documents d
                  where d.status = 'paid'
                    and d.paid_minor <> d.total_minor - coalesce((
                        select sum(c.receivable_relief_minor)
                          from billing_document_credits c
                         where c.billing_document_id = d.id
                    ), 0)"
            );

            if ((int) $check->wrong > 0) {
                throw new RuntimeException("{$check->wrong} paid billing documents did not receive their paid amount.");
            }
        } finally {
            foreach ($tables as $table) {
                DB::statement("alter table {$table} force row level security");
            }
        }
    }

    public function down(): void
    {
        // paid_minor is lost on the way down. Harmless while every payment is
        // a full one — the up() backfill recomputes it exactly — and the day
        // part payments exist, this rollback has to refuse instead.
        DB::statement('alter table billing_documents drop constraint billing_documents_paid_within_total');

        $this->freeze(['paid', 'void', 'uncollectible', 'credited'], false);

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn('paid_minor');
        });
    }

    /**
     * The freeze trigger of 2026_10_22, with `paid_minor` movable in up —
     * upward, and only with `open → paid` — and exactly as before in down.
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

                -- What was paid only grows, and only when an open document is
                -- paid: a credit note's split is read from it, and a raise on
                -- an open document would owe back money that never arrived.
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
