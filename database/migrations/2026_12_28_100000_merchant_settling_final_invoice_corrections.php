<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * v1.38.1 — owner decision 2026-12-25 (HUMAN-QUEUE #155 (6)): after a final
 * invoice that settled a deposit (`settles_deposit`), a later balance payment
 * is a CORRECTION of that final invoice which increases it — not a plain
 * invoice. Such a correction answers a payment, not a refund: it has a parent
 * and no `merchant_refund_id`. A storno still always answers a refund.
 *
 * No new column: a correction without a refund is the increasing one, by
 * construction (the reversal check below and the application agree), and its
 * identity is frozen by the existing trigger (kind, parent, refund, payment).
 *
 * The one-own-document-per-payment guarantee now covers that correction too:
 * a payment is answered by a primary document OR by its own correction, never
 * both. The new index is built first, then the old one goes: no moment without
 * the guarantee. Relaxing a check and widening a unique index's predicate
 * are expand-only; every existing row satisfies both.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create unique index merchant_fiscal_documents_payment_own_unique on merchant_fiscal_documents (tenant_id, livemode, merchant_payment_id)
            where (kind in ('advance_invoice','final_invoice','invoice') and not settles_deposit) or (kind = 'correction' and merchant_refund_id is null)");
        DB::statement('drop index merchant_fiscal_documents_primary_payment_unique');

        DB::statement('alter table merchant_fiscal_documents drop constraint merchant_fiscal_documents_reversal_check');
        // A storno / correction names what it corrects; a storno and every refund-answering
        // document answer a refund; only a correction may answer a payment instead.
        DB::statement("alter table merchant_fiscal_documents add constraint merchant_fiscal_documents_reversal_check
            check ((kind in ('storno','correction')) = (parent_document_id is not null)
                and (merchant_refund_id is null or kind in ('storno','correction'))
                and (kind <> 'storno' or merchant_refund_id is not null))");
    }

    /**
     * Unsafe once a correction answers a payment: the old check refuses it. It refuses then.
     * Under FORCE RLS a non-superuser owner may read the table as empty; the real guard is the
     * old check itself — added back below with validation, it sees every row and fails on such
     * a correction, rolling the step back.
     */
    public function down(): void
    {
        if (DB::table('merchant_fiscal_documents')->where('kind', 'correction')->whereNull('merchant_refund_id')->exists()) {
            throw new RuntimeException('merchant_fiscal_documents has corrections that answer a balance payment (no merchant_refund_id): this migration cannot be rolled back without them. Settle that by hand first.');
        }

        DB::statement('alter table merchant_fiscal_documents drop constraint merchant_fiscal_documents_reversal_check');
        DB::statement("alter table merchant_fiscal_documents add constraint merchant_fiscal_documents_reversal_check
            check ((kind in ('storno','correction')) = (parent_document_id is not null and merchant_refund_id is not null))");

        DB::statement("create unique index merchant_fiscal_documents_primary_payment_unique on merchant_fiscal_documents (tenant_id, livemode, merchant_payment_id)
            where kind in ('advance_invoice','final_invoice','invoice') and not settles_deposit");
        DB::statement('drop index if exists merchant_fiscal_documents_payment_own_unique');
    }
};
