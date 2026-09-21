<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a receivable was given up on.
 *
 * The document already records when it was finalised and when it was voided;
 * being written off was the one transition with no moment of its own. It did
 * not matter until the owner's decision of 2026-09-20 left un-reversed VAT
 * standing on written-off claims, and `ventpay:reverse-vat` grew a list of
 * what is waiting — ordered OLDEST FIRST, because the right to reduce output
 * tax under Áfa tv. 77. § (7) does not stay open for ever.
 *
 * That list was ordering by `updated_at`, which is not the same fact at all:
 * it moves on any write — a dunning pass, a credit note, a payment attempt —
 * so a receivable written off a year ago and touched last week sorted to the
 * BOTTOM, which is precisely the item the list exists to surface. The second
 * reviewer caught it, and the column is the honest fix: a list ordered by
 * something that means something else is worse than no list, because it
 * looks like one.
 *
 * Backfilled from `updated_at` for the rows that already exist — the best
 * available reading of a fact nobody recorded, and better than null, which
 * would sort them nowhere. Said out loud rather than left to be discovered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->timestampTz('written_off_at')->nullable();
        });

        // THE TRIGGER FIRST, then the backfill. In the other order the backfill
        // is refused on any database that already holds a written-off document:
        // the freeze trigger is an allow-list, the OLD function has never heard
        // of this column, and `to_jsonb(new) - movable` sees a row that changed.
        // Green on an empty test database, a stopped deploy on a real one — the
        // second reviewer reproduced it with a single `uncollectible` row.
        //
        // The column this one has to let move exactly once, when the document
        // is written off.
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
                    'billing_run_id'
                ];
            begin
                if new.status is distinct from old.status then
                    if not (
                        (old.status = 'draft' and new.status in ('open', 'void'))
                        or (old.status = 'open' and new.status in ('paid', 'void', 'uncollectible'))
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

                -- The same, for the write-off: a moment that has happened does
                -- not un-happen, and moving it would move an item's place in
                -- the reversal queue.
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

        DB::statement(
            "update billing_documents set written_off_at = updated_at where status = 'uncollectible'"
        );

        // NOT VALID, then VALIDATE — and said plainly: INSIDE ONE
        // TRANSACTION this buys nothing. Laravel wraps a migration in a
        // transaction wherever the grammar supports it, Postgres does, and
        // `ADD CONSTRAINT ... NOT VALID` takes the ACCESS EXCLUSIVE lock at
        // that point and holds it to commit — so the `VALIDATE` walks the
        // table behind the same lock, not the weaker one it would take on its
        // own. The two-step shape is kept because it is the repo's rule and
        // because the day this migration runs outside a transaction it starts
        // paying off; what is NOT kept is the sentence claiming a shorter
        // lock, which measured nothing. `billing_documents` is small enough
        // today that the scan is not worth splitting the migration for.
        DB::statement(
            "alter table billing_documents add constraint billing_documents_written_off_consistently
             check ((status = 'uncollectible') = (written_off_at is not null)) not valid"
        );

        DB::statement(
            'alter table billing_documents validate constraint billing_documents_written_off_consistently'
        );
    }

    public function down(): void
    {
        DB::statement('alter table billing_documents drop constraint billing_documents_written_off_consistently');

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn('written_off_at');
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
                    'updated_at',
                    'credited_total_minor',
                    'credited_tax_minor',
                    'vat_reversed_at',
                    'billing_run_id'
                ];
            begin
                if new.status is distinct from old.status then
                    if not (
                        (old.status = 'draft' and new.status in ('open', 'void'))
                        or (old.status = 'open' and new.status in ('paid', 'void', 'uncollectible'))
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

                if new.vat_reversed_at is distinct from old.vat_reversed_at and old.vat_reversed_at is not null then
                    raise exception
                        'The VAT on billing document % has already been reversed.', old.id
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
};
