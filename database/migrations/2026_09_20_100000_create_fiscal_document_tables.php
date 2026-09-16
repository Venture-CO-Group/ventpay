<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fiscal documents, and the record of every attempt to obtain one
 * (specifikáció 13).
 *
 * The shape of these tables follows from one prohibition and one rule.
 *
 * The prohibition: ventPay never generates a fiscal serial number. What is
 * stored here came back from an invoicing provider, and the schema says so —
 * a document cannot be `issued` without the number and the external id the
 * provider gave it, and a `failed` one cannot carry either. Without those
 * checks the table could hold a row asserting that an invoice exists when none
 * does, which is the exact claim the sixth prohibition is about.
 *
 * The rule: fiscal issuance is a separate lifecycle from payment and must never
 * block it (13.2). That is why this is its own table with its own states and
 * its own retry, rather than columns on billing_documents — a provider outage
 * stops invoicing and nothing else, and a card failure leaves no unissued
 * supply behind.
 *
 * `fiscal_document_attempts` is what a tax dispute is answered with, so it is
 * append-only by grant. It keeps the DIGEST of the outgoing payload and not the
 * payload: the question in a dispute is whether the same thing was sent again,
 * which a hash answers, and the payload carries a name, an address and amounts
 * that would otherwise sit here for the eight years the documents do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoicer_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('provider', 40);
            $table->boolean('active')->default(true);
            $table->string('display_name', 120);
            // No credentials. The agent key lives in the environment, like every
            // other secret — a column for it would be a column somebody dumps.
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
        });

        // Specifikáció 13.1: exactly one active invoicer per tenant, enforced by
        // the database. Two would mean which provider issues an invoice depends
        // on which row the query reached first — and serial number ranges live
        // per account at the provider, so the answer is not cosmetic.
        DB::statement(
            'create unique index invoicer_accounts_one_active on invoicer_accounts (tenant_id) where active'
        );

        Schema::create('fiscal_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('billing_document_id');
            $table->uuid('invoicer_account_id');
            $table->string('kind', 20);
            $table->string('state', 20);
            // What the provider called it. Null until it exists — and it cannot
            // be null once the state says issued.
            $table->string('external_id', 120)->nullable();
            $table->string('number', 60)->nullable();
            // Verbatim from the provider. ventPay never calls the tax authority
            // (the sixth prohibition); this is what it was told, not what it
            // concluded.
            $table->string('nav_status', 40)->default('not_reported');
            // Whether a provider that reports to the tax authority issued this,
            // or a placeholder driver handed out a number that only looks like
            // one. Without the column every later reader — an admin screen, a
            // report, a mail — sees `issued` and believes it.
            $table->boolean('is_fiscal')->default(false);
            $table->string('idempotency_key', 120);
            $table->timestampTz('issued_at')->nullable();
            // Where the PDF ended up. Null while it has not been archived — an
            // issued document with no PDF yet is an ordinary state, because the
            // number exists the moment the provider says so and the file is a
            // separate download that can fail on its own.
            $table->string('pdf_reference', 300)->nullable();
            // Why the last archiving attempt failed, if it did. A log line
            // scrolls away; this makes "which documents have no file" a query
            // rather than an investigation.
            $table->string('last_archive_error', 200)->nullable();
            $table->string('last_error_code', 60)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            // When the attempt in flight was taken. A lease rather than a
            // lock: a worker that dies mid-call would otherwise hold the
            // document for ever, and a row nobody may touch again is the same
            // outcome as a lost invoice.
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'state']);
            $table->unique(['tenant_id', 'id']);
        });

        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_document_same_tenant
             foreign key (tenant_id, billing_document_id) references billing_documents (tenant_id, id)
             on delete restrict'
        );
        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_account_same_tenant
             foreign key (tenant_id, invoicer_account_id) references invoicer_accounts (tenant_id, id)
             on delete restrict'
        );
        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_kind_allowed
             check (kind in (\'invoice\', \'storno\', \'correction\', \'proforma\', \'receipt\'))'
        );
        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_state_allowed
             check (state in (\'pending\', \'issued\', \'failed\', \'abandoned\'))'
        );
        // The sixth prohibition, in the schema. "Issued" means a provider gave
        // us a number; without one the row would assert an invoice exists.
        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_issued_has_number
             check (state <> \'issued\' or (external_id is not null and number is not null and issued_at is not null))'
        );
        // And the other direction: a failed attempt has no number to carry, so
        // a row holding one is a row whose state and content disagree.
        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_failed_has_no_number
             check (state <> \'failed\' or (external_id is null and number is null and issued_at is null))'
        );
        // A document the tax authority has never seen cannot carry a claim
        // about what the tax authority did with it. The null driver's numbers
        // are the case this exists for: `issued`, numbered, and not an invoice.
        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_only_fiscal_reports
             check (is_fiscal or nav_status = \'not_reported\')'
        );
        // One of each kind per document. A second invoice for the same supply
        // is two invoices for one sale; a storno alongside it is the next stage
        // of the same document's life and belongs here.
        DB::statement(
            'create unique index fiscal_documents_one_per_kind on fiscal_documents
             (tenant_id, billing_document_id, kind)'
        );
        // Specifikáció 13.2 puts a retry loop in front of issuing, and the third
        // prohibition forbids a state-changing call without a key. Unique,
        // because a repeated job must find the row rather than ask the provider
        // for a second real invoice.
        DB::statement(
            'create unique index fiscal_documents_idempotency on fiscal_documents (tenant_id, idempotency_key)'
        );

        Schema::create('fiscal_document_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('fiscal_document_id');
            $table->unsignedSmallInteger('attempt');
            // The digest, not the payload. See the class comment.
            $table->char('payload_digest', 64);
            $table->string('outcome', 20);
            $table->string('error_code', 60)->nullable();
            // What the provider said, short and redacted by the adapter. Not the
            // response body: that carries the buyer's name and address.
            $table->string('error_message', 200)->nullable();
            $table->timestampTz('attempted_at');
            $table->timestampsTz();

            $table->index(['tenant_id', 'fiscal_document_id']);
        });

        DB::statement(
            'alter table fiscal_document_attempts add constraint fiscal_document_attempts_document_same_tenant
             foreign key (tenant_id, fiscal_document_id) references fiscal_documents (tenant_id, id)
             on delete cascade'
        );
        DB::statement(
            'alter table fiscal_document_attempts add constraint fiscal_document_attempts_outcome_allowed
             check (outcome in (\'issued\', \'failed\', \'unknown\'))'
        );
        DB::statement(
            "alter table fiscal_document_attempts add constraint fiscal_document_attempts_digest_shape
             check (payload_digest ~ '^[0-9a-f]{64}\$')"
        );
        // One row per attempt number. Two rows claiming to be the third attempt
        // is a trail nobody can read in order.
        DB::statement(
            'create unique index fiscal_document_attempts_one_per_number on fiscal_document_attempts
             (tenant_id, fiscal_document_id, attempt)'
        );

        TenantPolicy::apply('invoicer_accounts', ['select', 'insert', 'update']);
        // The document moves through its states, so it can be updated. What it
        // cannot do is disappear: a fiscal document that was issued is a fact.
        TenantPolicy::apply('fiscal_documents', ['select', 'insert', 'update']);
        // Append-only, and this is the one that matters. A trail that can be
        // rewritten is not a defence in a dispute — it is a story.
        TenantPolicy::apply('fiscal_document_attempts', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_document_attempts');
        Schema::dropIfExists('fiscal_documents');
        Schema::dropIfExists('invoicer_accounts');
    }
};
