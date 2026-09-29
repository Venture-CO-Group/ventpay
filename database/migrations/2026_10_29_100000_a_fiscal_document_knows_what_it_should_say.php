<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What ventPay sent, beside what the invoicer says it printed
 * (HUMAN-QUEUE #62 (c)).
 *
 * ventPay's own figure is the source of truth — the billing document or the
 * credit note that asked for the fiscal document in the first place, both
 * frozen facts by the time a request goes out. What is added here is not a
 * second opinion: it is a place to WRITE DOWN what that figure was, so a
 * reconciliation can ask the one question that matters — does the invoicer's
 * own account of what it issued still agree with ours — without recomputing
 * the billing document from scratch every night.
 *
 * `expected_*` is written once the request is BUILT, on every attempt — the
 * amounts come from a frozen billing document or a frozen credit note, so
 * rewriting them is idempotent, and writing them on every attempt (rather
 * than once at the row's creation) is what makes them correct on a retry too:
 * the row is opened before its amounts are known, and building the request is
 * the earliest point they exist.
 *
 * `reported_*` is written only once the invoicer has actually answered —
 * `szamlanetto`/`szamlabrutto` on a fresh issue, `osszegek/totalossz/*` on a
 * query-back — and stays null everywhere the answer carried no total at all,
 * which the health check reads as "nothing to compare", not a mismatch.
 * `NULL-INV-…` numbers report nothing: a placeholder driver has no account to
 * agree or disagree with.
 *
 * A storno carries no amounts at all — it says the supply never happened, not
 * that it happened for a different figure — so both `expected_*` and
 * `reported_*` stay null on that kind, by construction rather than by a CHECK:
 * nothing ever builds a request with amounts for one.
 *
 * Additive only, and no re-grant: `TenantPolicy::apply('fiscal_documents', …)`
 * already grants `select, insert, update` at the TABLE level, and Postgres
 * has no notion of a privilege that stops at a column added afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->bigInteger('expected_net_minor')->nullable();
            $table->bigInteger('expected_vat_minor')->nullable();
            $table->bigInteger('expected_gross_minor')->nullable();
            $table->bigInteger('reported_net_minor')->nullable();
            $table->bigInteger('reported_gross_minor')->nullable();
            $table->char('amount_currency', 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->dropColumn([
                'expected_net_minor',
                'expected_vat_minor',
                'expected_gross_minor',
                'reported_net_minor',
                'reported_gross_minor',
                'amount_currency',
            ]);
        });
    }
};
