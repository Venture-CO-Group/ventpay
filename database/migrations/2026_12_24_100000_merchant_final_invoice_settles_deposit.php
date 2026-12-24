<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * v1.35.0 (BACKLOG V7b-utó (1), HUMAN-QUEUE #152 (a)): the final invoice "after
 * the appointment" — a booking paid only as a deposit, whose remainder ventPay
 * never charges. The consumer app asks for the final invoice; it deducts the
 * advance and follows no payment of its own, so it names the DEPOSIT's payment.
 *
 * Expand-only: one column with a default (every existing row is `false`), the
 * one-primary-document-per-payment index narrowed to the documents that follow
 * a payment, and its sibling for the settling one. The freeze trigger keeps the
 * flag immutable like the rest of the document's identity.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table merchant_fiscal_documents add column settles_deposit boolean not null default false');
        DB::statement("alter table merchant_fiscal_documents add constraint merchant_fiscal_documents_settles_deposit_check
            check (not settles_deposit or (kind = 'final_invoice' and advance_document_id is not null and merchant_refund_id is null))");

        // The new index first, then the old one goes: no moment without the guarantee.
        DB::statement("create unique index merchant_fiscal_documents_primary_payment_unique on merchant_fiscal_documents (tenant_id, livemode, merchant_payment_id)
            where kind in ('advance_invoice','final_invoice','invoice') and not settles_deposit");
        DB::statement('drop index merchant_fiscal_documents_primary_unique');
        // One settling final invoice per deposit (the advance index already allows one final per advance).
        DB::statement('create unique index merchant_fiscal_documents_settlement_unique on merchant_fiscal_documents (tenant_id, livemode, merchant_payment_id)
            where settles_deposit');

        $this->freeze(true);
    }

    /**
     * Unsafe once a settling final invoice exists: the old index would see two primary documents on
     * the deposit's payment, and the flag that tells them apart would be gone. It refuses then.
     * Under FORCE RLS a non-superuser owner may read the table as empty; the real guard is the old
     * unique index itself — rebuilt below before the column goes, its build sees every row and
     * fails on a deposit with both an advance and a settling final invoice, rolling the step back.
     */
    public function down(): void
    {
        if (DB::table('merchant_fiscal_documents')->where('settles_deposit', true)->exists()) {
            throw new RuntimeException('merchant_fiscal_documents has final invoices that settle a deposit (settles_deposit): this migration cannot be rolled back without losing what tells them apart from the payment\'s own document. Settle that by hand first.');
        }

        $this->freeze(false);
        DB::statement('drop index if exists merchant_fiscal_documents_settlement_unique');
        DB::statement("create unique index merchant_fiscal_documents_primary_unique on merchant_fiscal_documents (tenant_id, livemode, merchant_payment_id) where kind in ('advance_invoice','final_invoice','invoice')");
        DB::statement('drop index if exists merchant_fiscal_documents_primary_payment_unique');
        DB::statement('alter table merchant_fiscal_documents drop constraint if exists merchant_fiscal_documents_settles_deposit_check');
        DB::statement('alter table merchant_fiscal_documents drop column if exists settles_deposit');
    }

    private function freeze(bool $withFlag): void
    {
        $flag = $withFlag ? 'or new.settles_deposit is distinct from old.settles_deposit' : '';

        DB::statement("create or replace function merchant_fiscal_documents_freeze() returns trigger language plpgsql as \$\$
            begin
                if new.tenant_id is distinct from old.tenant_id or new.livemode is distinct from old.livemode
                    or new.merchant_id is distinct from old.merchant_id
                    or new.merchant_payment_id is distinct from old.merchant_payment_id
                    or new.customer_id is distinct from old.customer_id
                    or new.merchant_refund_id is distinct from old.merchant_refund_id
                    or new.kind is distinct from old.kind or new.currency is distinct from old.currency
                    or new.gross_minor is distinct from old.gross_minor
                    or new.parent_document_id is distinct from old.parent_document_id
                    or new.advance_document_id is distinct from old.advance_document_id
                    or new.fulfilment_date is distinct from old.fulfilment_date {$flag} then
                    raise exception 'A merchant fiscal document''s identity and gross cannot change after the insert.';
                end if;
                -- An issued document keeps its figures, its number and its handle.
                if old.state = 'issued' and (new.state <> 'issued' or new.number is distinct from old.number
                    or new.external_id is distinct from old.external_id
                    or new.net_minor is distinct from old.net_minor or new.vat_minor is distinct from old.vat_minor
                    or new.rate_bps is distinct from old.rate_bps or new.tax_rate_id is distinct from old.tax_rate_id
                    or new.buyer is distinct from old.buyer or new.line_description is distinct from old.line_description) then
                    raise exception 'An issued merchant fiscal document cannot change its figures, buyer snapshot, line text or number, or leave the issued state.';
                end if;
                return new;
            end \$\$");
    }
};
