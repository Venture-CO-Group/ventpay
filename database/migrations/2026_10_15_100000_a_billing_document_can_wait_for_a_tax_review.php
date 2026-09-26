<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A draft that the tax engine could not decide waits here (HUMAN-QUEUE #73).
 *
 * Until now the billing run wrote a hardcoded zero tax on every document. It
 * now asks the tax engine, and when the engine cannot decide — no billing
 * address, contradicting evidence, no rate on file — the document stays a
 * draft with the reason on it, and no tax determination is recorded:
 * `tax_determinations` allows ONE per document, and the one it keeps should be
 * the decision, not the refusal that preceded it.
 *
 * The check makes "a document in review cannot be finalised" a fact about the
 * database, not only about `finalize()`.
 *
 * Additive and nullable: nothing existing changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->string('tax_review_reason', 40)->nullable();
        });

        DB::statement(
            "alter table billing_documents add constraint billing_documents_tax_review_reason_known
             check (tax_review_reason is null or tax_review_reason in (
                'contradicting_evidence', 'insufficient_evidence', 'verification_unavailable',
                'no_rule', 'no_rate', 'rate_changed_within_document', 'invalid_tax_identity'
             ))"
        );

        DB::statement(
            "alter table billing_documents add constraint billing_documents_tax_review_only_on_draft
             check (tax_review_reason is null or status = 'draft')"
        );
    }

    public function down(): void
    {
        DB::statement('alter table billing_documents drop constraint billing_documents_tax_review_only_on_draft');
        DB::statement('alter table billing_documents drop constraint billing_documents_tax_review_reason_known');

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn('tax_review_reason');
        });
    }
};
