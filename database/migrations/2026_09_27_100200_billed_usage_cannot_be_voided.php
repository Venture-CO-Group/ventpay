<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A billed usage record cannot be voided — in the database, not only in PHP.
 *
 * The previous guard fired when the billing reference CHANGED, so setting
 * `voided_at` while leaving the reference alone went straight through. The
 * rule that a billed mistake is corrected with a credit note and never by
 * editing what the invoice was made of was therefore enforced by one `if` in
 * one method, and anything reaching the table another way — a later importer,
 * a console script, a second code path — would have walked past it.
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
                    or new.reference is distinct from old.reference
                    or new.sequence is distinct from old.sequence
                then
                    raise exception 'A usage record is evidence; only its billing reference and its voiding may change.';
                end if;

                if old.billed_on_document_id is not null
                    and new.billed_on_document_id is distinct from old.billed_on_document_id
                then
                    raise exception 'A usage record has already been billed; its document cannot change.';
                end if;

                if old.billed_on_document_id is not null
                    and new.voided_at is distinct from old.voided_at
                then
                    -- It is on an invoice. Taking it out of the reckoning now
                    -- would leave the document claiming a quantity the
                    -- evidence no longer supports; a billed mistake is
                    -- corrected with a credit note.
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
                if new.subscription_id is distinct from old.subscription_id
                    or new.meter_key is distinct from old.meter_key
                    or new.quantity is distinct from old.quantity
                    or new.occurred_at is distinct from old.occurred_at
                    or new.reference is distinct from old.reference
                then
                    raise exception 'A usage record is evidence; only its billing reference may change.';
                end if;

                return new;
             end;
             $$ language plpgsql"
        );
    }
};
