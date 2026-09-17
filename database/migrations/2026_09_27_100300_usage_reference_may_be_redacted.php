<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One named way for a reference to change: redaction.
 *
 * The retention sweep has to remove the reporter's own batch name — reporters
 * put usernames and addresses in that field — while keeping the row, because
 * the row is the evidence behind a line on a fiscal document that keeps its
 * own years. Deleting it would mean nobody could say afterwards what a charge
 * was made of.
 *
 * The exception is narrow and one-way: only on a row that has already been
 * billed, only to a value that says it is a redaction, and never back. A
 * reference cannot become another reporter's string, and cannot be restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "create or replace function ventpay_usage_is_append_only() returns trigger as $$
             begin
                if new.id is distinct from old.id
                    or new.subscription_id is distinct from old.subscription_id
                    or new.meter_key is distinct from old.meter_key
                    or new.quantity is distinct from old.quantity
                    or new.occurred_at is distinct from old.occurred_at
                    or new.recorded_at is distinct from old.recorded_at
                    or new.sequence is distinct from old.sequence
                then
                    raise exception 'A usage record is evidence; only its billing reference and its voiding may change.';
                end if;

                if new.reference is distinct from old.reference then
                    if old.billed_on_document_id is null
                        or old.reference like '[retention]-%'
                        or new.reference <> '[retention]-' || old.id::text
                    then
                        raise exception 'A usage reference may only be redacted, once, after it has been billed.';
                    end if;
                end if;

                if old.billed_on_document_id is not null
                    and new.billed_on_document_id is distinct from old.billed_on_document_id
                then
                    raise exception 'A usage record has already been billed; its document cannot change.';
                end if;

                if old.billed_on_document_id is not null
                    and new.voided_at is distinct from old.voided_at
                then
                    raise exception 'A usage record has already been billed; correct it with a credit note, not by voiding it.';
                end if;

                if old.voided_at is not null then
                    raise exception 'A voided usage record does not come back.';
                end if;

                return new;
             end;
             $$ language plpgsql"
        );
    }

    public function down(): void
    {
        DB::statement(
            "create or replace function ventpay_usage_is_append_only() returns trigger as $$
             begin
                if new.reference is distinct from old.reference then
                    raise exception 'A usage record is evidence; only its billing reference and its voiding may change.';
                end if;

                return new;
             end;
             $$ language plpgsql"
        );
    }
};
