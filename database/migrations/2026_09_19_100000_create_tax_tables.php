<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tax rates, the checks behind a decision, and the decisions themselves
 * (specifikáció 11).
 *
 * `tax_rates` is not tenant-scoped, like `currencies` and `fx_rates`: what a
 * member state charges on a day is a fact about that state, identical for
 * everybody, and a per-tenant copy would be a second place for it to be wrong.
 * A rate change is a new row and never an UPDATE — the specification is
 * explicit that a document stores the `tax_rate_id` rather than the
 * percentage, so that what it charged can be reconstructed years later. That
 * only holds if the row it points at cannot be edited underneath it.
 *
 * `vies_checks` and `tax_determinations` are append-only for the same reason
 * in a different key: they are the evidence that a decision was taken and on
 * what grounds. A tax audit asks "why did you charge nothing here", and the
 * answer has to be a row from the day, not a row as it stands today.
 *
 * `tax_evidences` holds COUNTRY CODES and nothing else. The specification asks
 * for the customer's location to be supported by two non-contradicting pieces
 * of evidence, and one of the sources is the checkout's IP address — which is
 * personal data, and which the fourteen prohibitions forbid storing raw. The
 * country is what the tax decision needs; the address is what a breach would
 * leak. Two things keep it that way, and it is worth saying which does what,
 * because the credit has been given wrongly in both directions here. The CHECK
 * — two upper-case letters — is the whole guard: it refuses an IP address, a
 * lowercase code and a two-digit string alike. The char(2) type refuses the
 * IP address FIRST, which is why it looks like the guard, but it is the
 * redundant one: remove it and the CHECK still holds; remove the CHECK and a
 * two-character non-country goes straight in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('country', 2);
            $table->string('kind', 20);
            // Basis points, integer. A percentage as a decimal is the same
            // mistake as money as a float, one layer up: 27% is 2700 and stays
            // an integer through the multiplication.
            $table->unsignedInteger('rate_bps');
            $table->date('valid_from');
            // Null means "still in force". A rate change closes the old row and
            // opens a new one; nothing is ever edited in place.
            $table->date('valid_to')->nullable();
            $table->string('source', 120);
            $table->timestampsTz();

            $table->index(['country', 'kind', 'valid_from']);
        });

        DB::statement("alter table tax_rates add constraint tax_rates_country_shape check (country ~ '^[A-Z]{2}$')");
        DB::statement(
            'alter table tax_rates add constraint tax_rates_kind_allowed
             check (kind in (\'standard\', \'reduced\', \'zero\', \'exempt\'))'
        );
        // Twenty thousand basis points is two hundred per cent — far past any
        // rate a member state has ever charged, and the point is not the
        // number but that a misplaced decimal cannot reach a document.
        DB::statement('alter table tax_rates add constraint tax_rates_rate_range check (rate_bps <= 20000)');
        DB::statement(
            'alter table tax_rates add constraint tax_rates_period_ordered
             check (valid_to is null or valid_to >= valid_from)'
        );
        // One rate of a kind in force at a time, per country — and this has to
        // be an exclusion constraint, not a unique index.
        //
        // A partial unique index on (country, kind, valid_from) where valid_to
        // is null catches only two open-ended rows starting on the same day. It
        // lets through two open-ended rows with different starts, and any
        // closed row overlapping an open one — which is what a hand-loaded
        // table produces from one mistyped valid_to, and these rates are loaded
        // by a person (HUMAN-QUEUE #45). Two rows in force on a day makes
        // "which rate applied" a question with two answers, settled by whichever
        // the scan reached first, and the document would cite the winner and
        // look perfectly consistent with itself.
        //
        // daterange is half-open, so a rate ending on the 30th and one starting
        // on the 1st do not overlap; the +1 turns the inclusive valid_to the
        // column means into the exclusive upper bound the range wants. A null
        // valid_to becomes an unbounded end, which is exactly "still in force".
        DB::statement('create extension if not exists btree_gist');
        DB::statement(
            "alter table tax_rates add constraint tax_rates_no_overlap
             exclude using gist (
                 country with =,
                 kind with =,
                 daterange(valid_from, case when valid_to is null then null else valid_to + 1 end, '[)') with &&
             )"
        );

        Schema::create('vies_checks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('vat_number', 20);
            $table->char('country', 2);
            $table->timestampTz('requested_at');
            $table->boolean('valid');
            // The service's own reference for the consultation. This is what a
            // tax authority accepts as proof that the number was checked on the
            // day — our own log is not evidence of anything.
            $table->string('consultation_number', 64)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'vat_number', 'requested_at']);
        });

        DB::statement("alter table vies_checks add constraint vies_checks_country_shape check (country ~ '^[A-Z]{2}$')");
        DB::statement(
            // The + and * are Ireland's legacy shape (IE1+23456A), still live
            // for existing registrations and still in the Commission's own
            // format list. Without them such a customer cannot be invoiced at
            // all — the context throws before the engine starts.
            "alter table vies_checks add constraint vies_checks_vat_shape
             check (vat_number ~ '^[A-Z]{2}[0-9A-Z+*]{2,18}$')"
        );
        // The composite key a determination's citation hangs off, so a decision
        // can never cite another tenant's verification.
        DB::statement(
            'alter table vies_checks add constraint vies_checks_tenant_id_unique unique (tenant_id, id)'
        );

        Schema::create('tax_determinations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('billing_document_id')->nullable();
            $table->string('treatment', 20);
            // Null on a decision that could not be taken: a manual review has
            // no place of supply, because choosing one is exactly the judgement
            // the specification says a machine must not make.
            $table->char('place_of_supply', 2)->nullable();
            $table->uuid('tax_rate_id')->nullable();
            $table->unsignedInteger('rate_bps');
            $table->uuid('vies_check_id')->nullable();
            // What a document says. The legal basis, in the wording the
            // specification names for the zero-rated cases.
            $table->string('reference', 60);
            // Why a decision could not be taken, from a closed set. Separate
            // from the reference because they are read by different people for
            // different reasons: one goes on an invoice, the other tells whoever
            // works the review queue what to do about this item. Appending the
            // second to the first put an engineering word — "contradicting" —
            // into the field an invoice quotes, and made the column's length a
            // function of how the next reason happens to be phrased.
            $table->string('review_reason', 40)->nullable();
            // What established the place of supply. Recorded rather than
            // inferred: the recorder used to work it out from what was present,
            // and could not recognise the one ground that leaves no other trace
            // — an unverified domestic VAT number — so it refused decisions the
            // engine legitimately takes.
            $table->string('grounds', 30)->nullable();
            $table->timestampTz('decided_at');
            $table->timestampsTz();

            $table->index(['tenant_id', 'billing_document_id']);
            $table->foreign('tax_rate_id')->references('id')->on('tax_rates')->restrictOnDelete();
        });

        // The verification a decision rests on, anchored like the rest of the
        // chain — it carries the consultation number, the part a tax authority
        // accepts as evidence. Unanchored, a determination could cite a row
        // that does not exist, or another tenant's.
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_vies_same_tenant
             foreign key (tenant_id, vies_check_id) references vies_checks (tenant_id, id) on delete restrict'
        );

        // The composite key the evidence rows hang off, so a piece of evidence
        // can never be attached to another tenant's determination.
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_tenant_id_unique unique (tenant_id, id)'
        );

        // And the document itself, for the same reason. This was the link that
        // actually stayed loose while a comment claimed the other one was the
        // last: every test passed a random uuid as the document id, so nothing
        // ever noticed. A determination that cites a document nobody can find
        // is a tax decision with no subject.
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_document_same_tenant
             foreign key (tenant_id, billing_document_id) references billing_documents (tenant_id, id)
             on delete restrict'
        );

        // One decision per document. The table is append-only, so a second
        // determination for the same document could never be reconciled with
        // the first: both would stand and nothing would say which one the
        // document charged. A re-determination is refused rather than recorded
        // — if a document's tax has to change, the document is voided and
        // reissued, which is how every other correction in this system works.
        DB::statement(
            'create unique index tax_determinations_one_per_document on tax_determinations
             (tenant_id, billing_document_id) where billing_document_id is not null'
        );

        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_treatment_allowed
             check (treatment in (\'domestic\', \'reverse_charge\', \'oss\', \'outside_scope\', \'manual_review\'))'
        );
        DB::statement(
            "alter table tax_determinations add constraint tax_determinations_place_shape
             check (place_of_supply is null or place_of_supply ~ '^[A-Z]{2}$')"
        );
        // A decision that charges tax names the row it charged from. Without
        // this the specification's "the document stores the tax_rate_id" is a
        // convention, and a determination with a rate and no citation is one
        // nobody can reconstruct.
        // An implication, not a biconditional. The obvious form — (rate_bps = 0)
        // = (tax_rate_id is null) — also forbids citing a row whose rate is
        // zero, and specifikáció 11.4 has a `zero` kind precisely for that: a
        // real rate row, with a source, where the citation is the whole point.
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_rate_cited
             check (tax_rate_id is not null or rate_bps = 0)'
        );
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_review_undecided
             check (treatment <> \'manual_review\' or (place_of_supply is null and tax_rate_id is null))'
        );
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_grounds_allowed
             check (grounds is null or grounds in
                 (\'evidence\', \'customer_declaration\', \'verified_vat_number\', \'domestic_vat_number\'))'
        );
        // A decision naming a place of supply says what established it.
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_grounds_present
             check (place_of_supply is null or treatment = \'manual_review\' or grounds is not null)'
        );
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_reason_allowed
             check (review_reason is null or review_reason in
                 (\'contradicting_evidence\', \'insufficient_evidence\', \'verification_unavailable\', \'no_rule\'))'
        );
        // A review always has a reason. A decision normally has none — with one
        // exception, and it is not a loophole: a decision taken while the
        // verification service was unreachable is an ordinary decision that
        // somebody may have to revisit, and HUMAN-QUEUE #44 turns on being able
        // to find those afterwards. Without the mark the row is
        // indistinguishable from a decision taken on a complete answer.
        DB::statement(
            'alter table tax_determinations add constraint tax_determinations_reason_matches_treatment
             check (
                 (treatment = \'manual_review\' and review_reason is not null)
                 or (treatment = \'oss\' and (review_reason is null or review_reason = \'verification_unavailable\'))
                 or (treatment not in (\'manual_review\', \'oss\') and review_reason is null)
             )'
        );

        Schema::create('tax_evidences', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('tax_determination_id');
            $table->string('kind', 30);
            // The country, and only the country. Two letters is not a size
            // limit here — it is the prohibition on storing a raw IP, enforced
            // by the column rather than by whoever writes to it.
            $table->char('country', 2);
            $table->timestampsTz();

            $table->index(['tenant_id', 'tax_determination_id']);
        });

        DB::statement(
            'alter table tax_evidences add constraint tax_evidences_determination_same_tenant
             foreign key (tenant_id, tax_determination_id) references tax_determinations (tenant_id, id) on delete cascade'
        );
        DB::statement(
            "alter table tax_evidences add constraint tax_evidences_country_shape check (country ~ '^[A-Z]{2}$')"
        );
        DB::statement(
            'alter table tax_evidences add constraint tax_evidences_kind_allowed
             check (kind in (\'billing_address\', \'ip_country\', \'payment_method_country\', \'phone_country\'))'
        );

        // Not tenant-scoped, and no policy: what a member state charges is the
        // same fact for everybody.
        //
        // Read only, and that is deliberate. Nothing in the application writes
        // rates — loading them is a human act with a source against each row
        // (HUMAN-QUEUE #45) — and this table is global, so a write reachable
        // from a request path would be one tenant's bug changing every tenant's
        // VAT. The insert grant arrives with the loader that needs it.
        DB::statement('grant select on tax_rates to '.(string) Config::get('ventpay.tenancy.app_role'));

        // The other three are the tenant's own record of its own decisions, and
        // all three are append-only. A re-check and a re-determination are new
        // rows: what a document charged has to stay readable as it stood on the
        // day, not as somebody would write it today.
        TenantPolicy::apply('vies_checks', ['select', 'insert']);
        TenantPolicy::apply('tax_determinations', ['select', 'insert']);
        TenantPolicy::apply('tax_evidences', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_evidences');
        Schema::dropIfExists('tax_determinations');
        Schema::dropIfExists('vies_checks');
        Schema::dropIfExists('tax_rates');
    }
};
