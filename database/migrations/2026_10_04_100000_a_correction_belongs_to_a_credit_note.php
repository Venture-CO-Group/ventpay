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
 *   for one supply is a real, numbered, reported document) still holds.
 * - one `correction` per CREDIT NOTE, because that is what a correction
 *   corrects. Two credit notes are two corrections; asking twice for the same
 *   one is the retry the idempotency key already covers.
 *
 * The column is nullable because the other four kinds have no credit note, and
 * a CHECK ties the two facts together so neither can drift: a correction has
 * one, nothing else may.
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
             check ((kind = 'correction') = (billing_document_credit_id is not null))"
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

    public function down(): void
    {
        // No rows are deleted. `fiscal_documents` records what a provider was
        // asked for and what it answered; a rollback is not a reason to forget
        // that a real, numbered document exists. The wider index comes back
        // the way it was, and a second correction on one document simply
        // becomes impossible again — which is the state this migration found.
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
