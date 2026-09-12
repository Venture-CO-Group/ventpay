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
                -- The status graph of specifikáció 10.2, in the one place
                -- nothing can go round. Written as an allow-list: stated as
                -- "not backwards" it would have to anticipate every status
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

                if old.status = 'draft' then
                    return new;
                end if;

                -- The status and the moments that record a status change are
                -- the only columns a finalised document may move on.
                -- `tax_minor` is in the list and is unreachable on its own:
                -- a tax change that keeps the head consistent must move
                -- `total_minor` too, which is guarded below, and one that does
                -- not is refused by the total-adds-up constraint before this
                -- ever runs. It stays named because M3 writes that column and
                -- the next person reading this list will look for it.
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
                    -- Nulling the run reference is allowed; re-pointing it is
                    -- not. The run log is operational and has a retention
                    -- rule, so pruning it has to be able to detach a document
                    -- that names a run being deleted — and a frozen document
                    -- that cannot be detached makes the retention rule
                    -- unenforceable the first time anybody finalises anything.
                    -- Saying which run raised it is metadata; saying a
                    -- different one did would be a claim about the money.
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

                -- FOR SHARE: without it this reads under READ COMMITTED and
                -- can see `draft` while finalize() is committing `open` on
                -- the same row, letting a line land on a document that is
                -- already frozen. M3's tax line arrives on exactly this path,
                -- which is the reason finalize() took the lock at all.
                select status into document_status
                  from billing_documents
                 where id = document_id
                   for share;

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
