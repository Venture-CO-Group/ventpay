<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a person established what actually exists at the provider.
 *
 * A storno whose outcome could not be determined is not re-sent: asking again
 * could cancel one invoice twice, and that is not recoverable from here. The
 * refusal tells the operator to go and look, then reopen the document.
 *
 * Except that reopening did not help, and the reason is a conflation worth
 * naming. `fiscal_documents.attempts` is a RETRY BUDGET — the number the
 * claim compares against and the ceiling that abandons a document. It is not
 * the history of what was asked; that is `fiscal_document_attempts`, one row
 * per attempt with its digest and outcome, standing for eight years beside
 * the documents.
 *
 * Because reopening deliberately preserves `attempts` — which is right, a
 * reopening does not unmake a request that was sent — every reopened storno
 * came back on attempt two or more, took the query-back branch, found
 * nothing (which is exactly what the operator had just established), and
 * refused again with the same code. A loop with no exit but the ceiling.
 *
 * So the fact the operator contributes gets somewhere to live. It is not
 * "try again": it is "I have looked, and I can tell you the provider has
 * nothing". That authorises exactly ONE send — the claim clears it — because
 * after we have asked once the state is unknown again, and this column must
 * never become a standing permission to re-send.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->timestampTz('outcome_established_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->dropColumn('outcome_established_at');
        });
    }
};
