<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An order that a timestamp cannot give, and a way out of a bad report.
 *
 * `occurred_at` is `timestamp(0)` — `timestampTz()` truncates — so two
 * readings in the same second are indistinguishable by it, and the `last`
 * aggregation was falling back to a random uuid to break the tie. Measured:
 * three readings of 10, 20 and 30 at the same moment returned 20. The invoice
 * total was not deterministic. This is the fifth table in this system to need
 * the same column: a timestamp answers WHEN, never IN WHAT ORDER.
 *
 * And a way out. A usage record is append-only on purpose, but a reporter that
 * sends nanoseconds where it meant milliseconds writes a quantity that cannot
 * be priced — and the run then fails for that subscription every hour for
 * ever, with no path back that is not a DBA with a psql prompt. Voiding is
 * that path: the row stays, says it was voided and why, and stops counting.
 * Deleting it would take the evidence with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create sequence usage_records_sequence_seq');

        Schema::table('usage_records', function (Blueprint $table): void {
            $table->bigInteger('sequence')->default(new Expression("nextval('usage_records_sequence_seq')"));
            $table->timestampTz('voided_at')->nullable();
            $table->string('void_reason', 190)->nullable();
        });

        DB::statement('alter sequence usage_records_sequence_seq owned by usage_records.sequence');
        DB::statement('grant usage on sequence usage_records_sequence_seq to '.$this->role());

        DB::statement(
            'alter table usage_records add constraint usage_records_void_has_a_reason
             check ((voided_at is null and void_reason is null) or (voided_at is not null and void_reason is not null))'
        );

        // A quantity nobody can price is a quantity nobody should accept. The
        // ceiling is far above any real meter, and low enough that any unit
        // price below about nine million minor units can still multiply by it
        // — which is every price anybody has. Above that the multiplication
        // raises rather than wrapping, which is the right failure and is
        // covered elsewhere.
        DB::statement(
            'alter table usage_records add constraint usage_records_quantity_is_sane
             check (quantity <= 1000000000000)'
        );

        // A billed record names a document that exists. Without this the
        // column could point anywhere, and "which invoice charged this" —
        // the whole reason the column is there — would have no answer.
        DB::statement(
            'alter table usage_records add constraint usage_records_billed_on_a_real_document
             foreign key (tenant_id, billed_on_document_id)
             references billing_documents (tenant_id, id)'
        );

        // The unbilled lookup is the hot path, and it asks for NULL. A partial
        // index is the whole table early on and a sliver of it later, which is
        // the shape the query has.
        DB::statement(
            'create index usage_records_unbilled_partial
             on usage_records (tenant_id, subscription_id, meter_key, sequence)
             where billed_on_document_id is null and voided_at is null'
        );

        // The trigger protected the facts and left three columns open.
        // Measured through the application role: `recorded_at`, `id` and an
        // arbitrary `billed_on_document_id` were all writable, and the billing
        // reference could be set back to NULL — a re-billing path nobody
        // declared.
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
                    -- Once a document has billed it, that is what happened.
                    -- Clearing the reference would be a re-billing path
                    -- nobody declared, and pointing it elsewhere would make
                    -- an invoice claim a quantity it never carried.
                    raise exception 'A usage record has already been billed; its document cannot change.';
                end if;

                if old.voided_at is not null then
                    raise exception 'A voided usage record does not come back.';
                end if;

                return new;
             end;
             $$ language plpgsql"
        );

        // Nothing updates a meter from the application, and rewriting an
        // aggregation would silently re-price every unbilled record behind it.
        DB::statement('revoke update on meters from '.$this->role());
    }

    public function down(): void
    {
        DB::statement('grant update on meters to '.$this->role());
        DB::statement('drop index if exists usage_records_unbilled_partial');
        DB::statement('alter table usage_records drop constraint if exists usage_records_billed_on_a_real_document');
        DB::statement('alter table usage_records drop constraint if exists usage_records_quantity_is_sane');
        DB::statement('alter table usage_records drop constraint if exists usage_records_void_has_a_reason');

        Schema::table('usage_records', function (Blueprint $table): void {
            $table->dropColumn(['sequence', 'voided_at', 'void_reason']);
        });

        DB::statement('drop sequence if exists usage_records_sequence_seq');
    }

    private function role(): string
    {
        $role = (string) config('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/i', $role) !== 1) {
            throw new RuntimeException("Refusing to grant to '{$role}'.");
        }

        return $role;
    }
};
