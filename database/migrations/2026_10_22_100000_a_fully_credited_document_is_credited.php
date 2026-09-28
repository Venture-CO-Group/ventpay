<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A fifth end: `credited` (HUMAN-QUEUE #65, owner decision of 2026-09-28).
 *
 * An open document that credit notes have taken down to nothing owed was left
 * `open` — collection and the dunning ladder learned to ask the outstanding
 * amount rather than the status, but a report, an export or an admin screen
 * reading the status alone saw a debt that was not there.
 *
 * Only from `open`. A PAID document credited in full stays paid: the money
 * arrived, and what the credit note created is money to give back, not a
 * claim that stopped existing. And only when the credited total IS the total
 * — a CHECK, so a status that says "nothing owed" cannot stand beside
 * figures that say otherwise.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->freeze(['paid', 'void', 'uncollectible', 'credited']);

        DB::statement('alter table billing_documents drop constraint billing_documents_status_known');
        DB::statement(
            "alter table billing_documents add constraint billing_documents_status_known
             check (status in ('draft', 'open', 'paid', 'void', 'uncollectible', 'credited'))"
        );

        DB::statement('alter table billing_documents drop constraint billing_documents_finalized_consistently');
        DB::statement(
            "alter table billing_documents add constraint billing_documents_finalized_consistently
             check (
                 (status = 'draft' and finalized_at is null)
                 or status = 'void'
                 or (status in ('open', 'paid', 'uncollectible', 'credited') and finalized_at is not null)
             )"
        );

        DB::statement(
            "alter table billing_documents add constraint billing_documents_credited_consistently
             check (status <> 'credited' or (credited_total_minor = total_minor and total_minor > 0))"
        );
    }

    public function down(): void
    {
        // Refused rather than rewritten: a credited document has no honest
        // older status to go back to, and the freeze trigger would not let it
        // go back to `open` anyway.
        if (DB::table('billing_documents')->where('status', 'credited')->exists()) {
            throw new RuntimeException('Billing documents are credited; this migration cannot be rolled back over them.');
        }

        DB::statement('alter table billing_documents drop constraint billing_documents_credited_consistently');

        DB::statement('alter table billing_documents drop constraint billing_documents_finalized_consistently');
        DB::statement(
            "alter table billing_documents add constraint billing_documents_finalized_consistently
             check (
                 (status = 'draft' and finalized_at is null)
                 or status = 'void'
                 or (status in ('open', 'paid', 'uncollectible') and finalized_at is not null)
             )"
        );

        DB::statement('alter table billing_documents drop constraint billing_documents_status_known');
        DB::statement(
            "alter table billing_documents add constraint billing_documents_status_known
             check (status in ('draft', 'open', 'paid', 'void', 'uncollectible'))"
        );

        $this->freeze(['paid', 'void', 'uncollectible']);
    }

    /**
     * The freeze trigger of 2026_10_06, with `open`'s way out as the only part
     * that differs between up and down.
     *
     * @param  list<string>  $fromOpen
     */
    private function freeze(array $fromOpen): void
    {
        foreach ($fromOpen as $status) {
            if (preg_match('/^[a-z_]+$/', $status) !== 1) {
                throw new RuntimeException("Refusing to build the freeze trigger from '{$status}'.");
            }
        }

        $open = "'".implode("', '", $fromOpen)."'";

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
                    'billing_run_id'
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
