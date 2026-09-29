<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
 * `reported_unreadable` is the THIRD outcome the review round of 2026-09-29
 * added: an element the answer DID carry, in a shape this adapter could not
 * parse — a comma decimal point, a thousands separator, an exponent, a sign
 * this adapter does not expect, or digits past what the currency's minor unit
 * can hold. That is not the same fact as "no total was reported", and
 * conflating the two would let a provider answer with garbage and have the
 * health check read it as "nothing to compare" — silence, when what actually
 * happened is a real disagreement this adapter merely could not quote a
 * number for.
 *
 * A storno carries no amounts at all — it says the supply never happened, not
 * that it happened for a different figure — so `expected_*`, `reported_*` and
 * `reported_unreadable` all stay at their defaults on that kind, by
 * construction rather than by a CHECK: nothing ever builds a request with
 * amounts for one, and nothing ever asks a storno's answer for a total.
 *
 * Additive only, and no re-grant: `TenantPolicy::apply('fiscal_documents', …)`
 * already grants `select, insert, update` at the TABLE level, and Postgres
 * has no notion of a privilege that stops at a column added afterwards.
 *
 * The FREEZE below is the same guarantee `freeze_finalized_billing_documents`
 * gives its own table, aimed at a narrower target: once an expected amount has
 * been written, it may be rewritten with the SAME figure (an idempotent
 * retry) but never with a DIFFERENT one — a document's expected total is a
 * frozen fact the moment it first exists, exactly as the billing document or
 * credit note behind it is.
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
            // See the class docblock: present but unreadable is a different
            // fact from absent, and only the first of the two is a reason to
            // alarm even when no number could be quoted for it.
            $table->boolean('reported_unreadable')->default(false);
            // WHEN A PERSON LAST REOPENED THIS ROW (review round of
            // 2026-09-29, part two). `outcome_established_at` looked like the
            // right column for this and was not: `claim()` nulls it on EVERY
            // attempt, deliberately — it authorises exactly one send — so the
            // very next failed retry after a `reopen()` would drop the row's
            // age straight back to `created_at`, and a document reopened
            // minutes ago would alarm as stuck again at the next run. This
            // column is written ONLY by `reopen()` and read ONLY by
            // `stuck()`'s age calculation; `claim()` and `release()` never
            // touch it, which is the whole point of it being a separate
            // column rather than a second meaning for an existing one.
            $table->timestampTz('reopened_at')->nullable();
        });

        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_expected_amounts_add_up
             check (expected_gross_minor is null or expected_gross_minor = expected_net_minor + expected_vat_minor)'
        );
        DB::statement(
            "alter table fiscal_documents add constraint fiscal_documents_amount_currency_shape
             check (amount_currency is null or amount_currency ~ '^[A-Z]{3}\$')"
        );

        DB::unprepared(<<<'SQL'
            create or replace function ventpay_fiscal_document_expected_amounts_frozen()
            returns trigger
            language plpgsql
            as $$
            begin
                -- Nothing to freeze until a first value exists — the row is
                -- opened before its amounts are known (see the class
                -- docblock), and the earliest write is not a rewrite.
                if old.expected_gross_minor is null then
                    return new;
                end if;

                if new.expected_net_minor is distinct from old.expected_net_minor
                    or new.expected_vat_minor is distinct from old.expected_vat_minor
                    or new.expected_gross_minor is distinct from old.expected_gross_minor
                    or new.amount_currency is distinct from old.amount_currency
                then
                    raise exception
                        'Fiscal document % already has an expected amount; it cannot become a different one.', old.id
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;
        SQL);

        DB::statement(
            'create trigger fiscal_documents_expected_amounts_frozen
             before update on fiscal_documents
             for each row execute function ventpay_fiscal_document_expected_amounts_frozen()'
        );
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists fiscal_documents_expected_amounts_frozen on fiscal_documents');
        DB::statement('drop function if exists ventpay_fiscal_document_expected_amounts_frozen()');

        DB::statement('alter table fiscal_documents drop constraint if exists fiscal_documents_amount_currency_shape');
        DB::statement('alter table fiscal_documents drop constraint if exists fiscal_documents_expected_amounts_add_up');

        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->dropColumn([
                'expected_net_minor',
                'expected_vat_minor',
                'expected_gross_minor',
                'reported_net_minor',
                'reported_gross_minor',
                'amount_currency',
                'reported_unreadable',
                'reopened_at',
            ]);
        });
    }
};
