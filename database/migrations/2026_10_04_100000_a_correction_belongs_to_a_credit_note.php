<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A fiscal correction belongs to a CREDIT NOTE, not to a billing document.
 *
 * HUMAN-QUEUE #62, owner decision of 2026-09-20: build the fiscal credit note
 * now, through Számlázz.hu, even though the live service has not been checked
 * yet (#51, #3). Wiring it up ran straight into an index:
 * `fiscal_documents_one_per_kind` is `(tenant_id, billing_document_id, kind)`,
 * which allows exactly ONE correction per document — and a document can be
 * credited many times. The second credit note would have collided with the
 * first, and the collision would have arrived as a unique-violation on a
 * provider call that had already been made.
 *
 * So the uniqueness splits in two, which is also the truer statement:
 *
 * - one `invoice`, `storno`, `proforma` or `receipt` per billing document —
 *   the original rule, unchanged, and the reason it existed (a second invoice
 *   for one supply is a real, numbered, reported document) still holds. A
 *   STORNO is deliberately among them: cancelling an invoice is something
 *   that happens to the invoice, and it can only happen once however many
 *   credit notes reach for it.
 * - one document per CREDIT NOTE, because a credit note produces exactly one
 *   fiscal document — a correction, or a storno when it takes back the whole
 *   invoice (specifikáció 13.3). Asking twice for the same one is the retry
 *   the idempotency key already covers.
 *
 * The column is nullable because a document may be issued, stornoed by hand or
 * proformaed with no credit note in sight, and a CHECK keeps the two facts
 * from drifting: only a correction or a storno may name one, and a correction
 * must.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->uuid('billing_document_credit_id')->nullable();
        });

        DB::statement(
            'alter table fiscal_documents
             add constraint fiscal_documents_credit_same_tenant
             foreign key (tenant_id, billing_document_credit_id)
             references billing_document_credits (tenant_id, id)'
        );

        DB::statement(
            "alter table fiscal_documents add constraint fiscal_documents_correction_has_a_credit
             check (
                 (kind = 'correction' and billing_document_credit_id is not null)
                 or (kind = 'storno')
                 or (kind not in ('correction', 'storno') and billing_document_credit_id is null)
             )"
        );

        DB::statement('drop index fiscal_documents_one_per_kind');

        // The four kinds that belong to the document itself. Same rule as
        // before, narrowed to exclude corrections.
        DB::statement(
            "create unique index fiscal_documents_one_per_kind on fiscal_documents
             (tenant_id, billing_document_id, kind) where kind <> 'correction'"
        );

        DB::statement(
            'create unique index fiscal_documents_one_per_credit on fiscal_documents
             (tenant_id, billing_document_credit_id)
             where billing_document_credit_id is not null'
        );
    }

    /**
     * AND IT REFUSES ONCE THE FEATURE HAS BEEN USED — deliberately, and said
     * out loud rather than discovered.
     *
     * No rows are deleted: `fiscal_documents` records what a provider was
     * asked for and what it answered, and a rollback is not a reason to forget
     * that a real, numbered, tax-reported document exists.
     *
     * Which means the wider index cannot come back the moment any document has
     * TWO corrections — the exact state this migration exists to allow. Postgres
     * refuses the unique index, the whole migration rolls back inside its
     * transaction, and the operator is left with the newer schema and a clear
     * error. That is the honest outcome: the alternative is deleting fiscal
     * history to make a rollback tidy.
     *
     * The second reviewer measured it and was right that the previous comment
     * claimed otherwise. Rolling this back on a live system is a decision, not
     * a command — and it has to start by deciding what happens to the second
     * correction.
     */
    public function down(): void
    {
        DB::statement('drop index fiscal_documents_one_per_credit');
        DB::statement('drop index fiscal_documents_one_per_kind');

        DB::statement(
            'create unique index fiscal_documents_one_per_kind on fiscal_documents
             (tenant_id, billing_document_id, kind)'
        );

        DB::statement('alter table fiscal_documents drop constraint fiscal_documents_correction_has_a_credit');
        DB::statement('alter table fiscal_documents drop constraint fiscal_documents_credit_same_tenant');

        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->dropColumn('billing_document_credit_id');
        });
    }
};
