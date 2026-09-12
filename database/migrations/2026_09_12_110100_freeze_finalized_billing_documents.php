<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A finalised billing document does not change (specifikáció 10.2).
 *
 * The freeze is the whole meaning of finalising: the amounts and, from M3,
 * the tax are fixed at that moment, and a rate that changes next month must
 * not reach back into a document a customer has already been shown. Enforced
 * here rather than in the application because the rule has to hold for a
 * migration, a console script and the next module too — the same reason the
 * ledger's append-only guarantee lives in its grants.
 *
 * What can still move is the status: open → paid, open → void,
 * open → uncollectible. That is the document's life, not its contents.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billing_document_frozen()
            returns trigger
            language plpgsql
            as $$
            begin
                if old.status = 'draft' then
                    return new;
                end if;

                -- The status and the moments that record a status change are
                -- the only columns a finalised document may move on.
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
                then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;
        SQL);

        DB::statement(
            'create trigger billing_documents_frozen
             before update on billing_documents
             for each row execute function ventpay_billing_document_frozen()'
        );

        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billing_line_frozen()
            returns trigger
            language plpgsql
            as $$
            declare
                document_status text;
                document_id uuid;
            begin
                document_id := coalesce(new.billing_document_id, old.billing_document_id);

                select status into document_status
                  from billing_documents
                 where id = document_id;

                -- A line whose document has gone is a cascade, not an edit.
                if document_status is null then
                    return coalesce(new, old);
                end if;

                if document_status <> 'draft' then
                    raise exception
                        'Billing document % is %, so its lines cannot be changed.', document_id, document_status
                        using errcode = 'restrict_violation';
                end if;

                return coalesce(new, old);
            end;
            $$;
        SQL);

        DB::statement(
            'create trigger billing_document_lines_frozen
             before insert or update or delete on billing_document_lines
             for each row execute function ventpay_billing_line_frozen()'
        );
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists billing_document_lines_frozen on billing_document_lines');
        DB::statement('drop trigger if exists billing_documents_frozen on billing_documents');
        DB::statement('drop function if exists ventpay_billing_line_frozen()');
        DB::statement('drop function if exists ventpay_billing_document_frozen()');
    }
};
