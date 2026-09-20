<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What has been credited, and whether the VAT has been reversed.
 *
 * HUMAN-QUEUE #55 and #1/b, owner decisions of 2026-09-19. Two running figures
 * and one moment, on the document itself:
 *
 * - `credited_total_minor` / `credited_tax_minor` — how much of this document
 *   has been taken back by credit notes, and how much of its frozen VAT went
 *   with it. A separate table would hold the same numbers; the document is the
 *   subject of the money, and a limit check that has to join to find out how
 *   much is left is a limit check somebody will forget to write.
 * - `vat_reversed_at` — when somebody established that Áfa tv. 77. § (7)
 *   applied to a written-off receivable. A boolean would say the same and
 *   answer nothing later; the moment says which return it belongs to.
 *
 * THE FREEZE TRIGGER BECOMES AN ALLOW-LIST, which is the real content of this
 * migration. It listed the columns a finalised document may NOT change, so
 * every column added since has been silently mutable — including the three
 * above, and including anything the next migration adds. That is the same
 * defect class the M6.2 review found in a privacy guard written as a list of
 * forbidden column names: a RENAME walked past it, and here an ADDITION does.
 *
 * Written the other way round, a new column is frozen by default and a
 * migration that wants it to move has to say so — in this function, where
 * somebody reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_documents', function (Blueprint $table): void {
            // Integer minor units beside the document's own currency, like
            // every other money column here. Default zero rather than
            // nullable: "nothing has been credited" is a number, not an
            // absence, and a nullable running total is an arithmetic trap.
            $table->bigInteger('credited_total_minor')->default(0);
            $table->bigInteger('credited_tax_minor')->default(0);
            $table->timestampTz('vat_reversed_at')->nullable();
        });

        DB::statement(
            'alter table billing_documents add constraint billing_documents_credit_within_total
             check (credited_total_minor >= 0 and credited_total_minor <= total_minor)'
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_credited_tax_within_tax
             check (credited_tax_minor >= 0 and credited_tax_minor <= tax_minor)'
        );

        // The VAT of an uncollectible receivable is reversed on a document
        // that was written off — nowhere else. A credit note reverses its own
        // tax base through its own entry, and letting both happen to one
        // document would reduce the same output tax twice.
        DB::statement(
            "alter table billing_documents add constraint billing_documents_vat_reversal_was_written_off
             check (vat_reversed_at is null or status = 'uncollectible')"
        );

        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billing_document_frozen()
            returns trigger
            language plpgsql
            as $$
            declare
                -- Everything a finalised document may still move on. An
                -- ALLOW-LIST: a column added by a later migration and not
                -- named here is frozen, which is the safe direction to be
                -- wrong in. The previous version of this function listed the
                -- frozen columns instead, so every column added after it was
                -- silently writable on an issued document.
                movable constant text[] := array[
                    -- The document's life: status, and the moments that record
                    -- a status change.
                    'status',
                    'voided_at',
                    'updated_at',
                    -- What credit notes have taken back (HUMAN-QUEUE #55).
                    -- These do not change what the document SAID — they record
                    -- what has since been taken off it, which is exactly the
                    -- thing a frozen document cannot express on its own.
                    'credited_total_minor',
                    'credited_tax_minor',
                    -- When the output tax on a written-off receivable was
                    -- reversed (HUMAN-QUEUE #1/b). A human act, after the
                    -- freeze, about the document rather than in it.
                    'vat_reversed_at',
                    -- Handled separately below: nulling it is allowed,
                    -- re-pointing it is not.
                    'billing_run_id'
                ];
            begin
                -- The status graph of specifikáció 10.2, in the one place
                -- nothing can go round. Written as an allow-list too: stated
                -- as "not backwards" it would have to anticipate every status
                -- anybody ever adds.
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

                -- A voided document stays voided, and a document that was
                -- never voided cannot acquire a moment of it. Un-voiding is
                -- how a reversal already sent to the ledger gets forgotten.
                if new.voided_at is distinct from old.voided_at and old.voided_at is not null then
                    raise exception
                        'Billing document % has already been voided.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- The same, for the tax reversal: the ledger has been told
                -- once, and an entry it has already made cannot be unmade.
                if new.vat_reversed_at is distinct from old.vat_reversed_at and old.vat_reversed_at is not null then
                    raise exception
                        'The VAT on billing document % has already been reversed.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if old.status = 'draft' then
                    return new;
                end if;

                -- Nulling the run reference is allowed; re-pointing it is not.
                -- The run log is operational and has a retention rule, so
                -- pruning it has to be able to detach a document that names a
                -- run being deleted — and a frozen document that cannot be
                -- detached makes the retention rule unenforceable the first
                -- time anybody finalises anything. Saying which run raised it
                -- is metadata; saying a different one did would be a claim
                -- about the money.
                if new.billing_run_id is distinct from old.billing_run_id
                    and new.billing_run_id is not null
                then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                -- And everything else, by subtraction. `to_jsonb` of the row
                -- minus the movable keys: if what is left differs, some frozen
                -- column moved, whether or not this function has ever heard of
                -- it.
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
        // The previous body, restored in full. A `down()` that leaves the
        // allow-list in place would quietly keep half of this migration.
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billing_document_frozen()
            returns trigger
            language plpgsql
            as $$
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

                if old.status = 'draft' then
                    return new;
                end if;

                if new.subtotal_minor is distinct from old.subtotal_minor
                    or new.discount_minor is distinct from old.discount_minor
                    or new.tax_minor is distinct from old.tax_minor
                    or new.total_minor is distinct from old.total_minor
                    or new.currency is distinct from old.currency
                    or new.period_start is distinct from old.period_start
                    or new.period_end is distinct from old.period_end
                    or new.subscription_id is distinct from old.subscription_id
                    or new.customer_id is distinct from old.customer_id
                    or new.finalized_at is distinct from old.finalized_at
                    or (new.billing_run_id is distinct from old.billing_run_id
                        and new.billing_run_id is not null)
                    or new.voids_document_id is distinct from old.voids_document_id
                then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;
        SQL);

        DB::statement('alter table billing_documents drop constraint billing_documents_vat_reversal_was_written_off');
        DB::statement('alter table billing_documents drop constraint billing_documents_credited_tax_within_tax');
        DB::statement('alter table billing_documents drop constraint billing_documents_credit_within_total');

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn(['credited_total_minor', 'credited_tax_minor', 'vat_reversed_at']);
        });
    }
};
