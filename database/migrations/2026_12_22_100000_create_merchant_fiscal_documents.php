<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Connect V7b (ADR 0012 8., HUMAN-QUEUE #152): the fiscal documents issued in a
 * merchant's name from the merchant's own invoicer account, and the guests'
 * billing details they are made out under.
 *
 * Expand-only: two new tables, nothing existing changes. NOT the ledger's
 * business (ADR 0012 6.): none of this money is Venture CO's, and no row here
 * reaches `journal_entries`. The fiscal serial number is the invoicer's — a
 * column for it, never a generator (6th prohibition).
 *
 * Born mode-scoped: every reference names its parent together with the world.
 * Money is BIGINT minor units + CHAR(3). The document's identity and gross are
 * immutable after the insert (trigger); its net/VAT split is resolved when the
 * first attempt prepares it (the rate in force that day) and is immutable once
 * the document is issued: a retry builds the same request, and a figure that
 * moved would be a different document. Deletes are refused by
 * the absence of a delete policy — retention is ten years (owner decision).
 */
return new class extends Migration
{
    private const KINDS = ['advance_invoice', 'final_invoice', 'invoice', 'storno', 'correction'];

    private const STATES = ['pending', 'issued', 'failed', 'abandoned'];

    private const ERROR_CODES = [
        'invoicer_not_configured', 'invoicer_key_invalid', 'invoicer_agent_api_not_in_plan', 'invoicer_rejected',
        'invoicer_unavailable', 'invoicer_key_not_test_account', 'buyer_data_missing', 'tax_profile_incomplete',
        'advance_invoice_ambiguous',
    ];

    public function up(): void
    {
        // The guest's details as the consumer app last gave them, per merchant.
        // PERSONAL DATA: name and address are what an invoice to a private
        // person must carry; kept while the merchant can still sell to them.
        Schema::create('merchant_fiscal_buyers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->uuid('customer_id');
            $table->string('name', 200);
            $table->char('country', 2);
            $table->string('postal_code', 20);
            $table->string('city', 100);
            $table->string('street', 200);
            $table->string('tax_number', 32)->nullable();
            $table->string('eu_vat_number', 32)->nullable();
            $table->string('email', 255)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'merchant_id', 'customer_id']);
        });

        Schema::create('merchant_fiscal_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('merchant_id');
            $table->uuid('merchant_payment_id');
            $table->uuid('customer_id');
            // The refund a storno / correction answers; unique, so an event
            // delivered twice opens one document.
            $table->uuid('merchant_refund_id')->nullable();
            $table->string('kind', 20);
            $table->string('state', 12);
            // The document a storno / correction corrects, and the advance a
            // final invoice deducts.
            $table->uuid('parent_document_id')->nullable();
            $table->uuid('advance_document_id')->nullable();
            $table->char('currency', 3);
            // The document's figures: what it STATES. A final invoice states
            // the whole price; the payment it follows is smaller. The gross is
            // known at the opening; the split into net and VAT is resolved when
            // the merchant's tax profile is read (null until then) and moves no
            // more once the document is issued.
            $table->bigInteger('net_minor')->nullable();
            $table->bigInteger('vat_minor')->nullable();
            $table->bigInteger('gross_minor');
            // Null with a resolved split: the merchant is alanyi adómentes. The
            // id of the table row (the spec stores the id, not the percentage).
            $table->integer('rate_bps')->nullable();
            $table->uuid('tax_rate_id')->nullable();
            $table->string('line_description', 255);
            $table->date('fulfilment_date');
            // The guest at the time of opening — PERSONAL DATA, kept with the
            // document for its retention. Null until the consumer app gave it.
            $table->jsonb('buyer')->nullable();
            // The invoicer's own serial number and handle: stored, never made.
            $table->string('number', 64)->nullable();
            $table->string('external_id', 128)->nullable();
            $table->string('nav_status', 24)->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->date('retain_until')->nullable();
            $table->string('pdf_reference', 255)->nullable();
            $table->string('last_archive_error', 200)->nullable();
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('claimed_at')->nullable();
            // Who holds the claim: re-asserted right before the send, so a worker whose lease lapsed cannot send.
            $table->uuid('claim_token')->nullable();
            // A reversal that failed only because the document it reverses failed: revived when that one issues.
            $table->boolean('inherited_failure')->default(false);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->string('last_error_code', 40)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->index(['tenant_id', 'livemode', 'merchant_payment_id'], 'merchant_fiscal_documents_payment_index');
            $table->index(['tenant_id', 'livemode', 'state', 'next_attempt_at'], 'merchant_fiscal_documents_due_index');
        });

        // One document per payment for the kinds a payment calls for; one per
        // refund; one final invoice per advance.
        DB::statement("create unique index merchant_fiscal_documents_primary_unique on merchant_fiscal_documents (tenant_id, livemode, merchant_payment_id) where kind in ('advance_invoice','final_invoice','invoice')");
        DB::statement('create unique index merchant_fiscal_documents_refund_unique on merchant_fiscal_documents (tenant_id, livemode, merchant_refund_id) where merchant_refund_id is not null');
        DB::statement("create unique index merchant_fiscal_documents_advance_unique on merchant_fiscal_documents (tenant_id, livemode, advance_document_id) where advance_document_id is not null and kind = 'final_invoice'");

        $this->sameMode('merchant_fiscal_buyers', 'merchant_id', 'merchants');
        $this->sameMode('merchant_fiscal_buyers', 'customer_id', 'customers');
        $this->sameMode('merchant_fiscal_documents', 'merchant_id', 'merchants');
        $this->sameMode('merchant_fiscal_documents', 'merchant_payment_id', 'merchant_payments');
        $this->sameMode('merchant_fiscal_documents', 'customer_id', 'customers');
        $this->sameMode('merchant_fiscal_documents', 'merchant_refund_id', 'merchant_refunds');
        $this->sameMode('merchant_fiscal_documents', 'parent_document_id', 'merchant_fiscal_documents');
        $this->sameMode('merchant_fiscal_documents', 'advance_document_id', 'merchant_fiscal_documents');

        $kinds = "'".implode("','", self::KINDS)."'";
        $states = "'".implode("','", self::STATES)."'";
        $errors = "'".implode("','", self::ERROR_CODES)."'";

        $checks = [
            'kind' => "kind in ({$kinds})",
            'state' => "state in ({$states})",
            'currency' => "currency ~ '^[A-Z]{3}\$'",
            'figures' => 'gross_minor > 0 and ((net_minor is null and vat_minor is null) or (vat_minor >= 0 and net_minor > 0 and net_minor + vat_minor = gross_minor))',
            'rate' => 'rate_bps is null or (rate_bps between 0 and 20000 and tax_rate_id is not null)',
            // A storno / correction names what it corrects and the refund it answers.
            'reversal' => "(kind in ('storno','correction')) = (parent_document_id is not null and merchant_refund_id is not null)",
            'advance' => "advance_document_id is null or kind = 'final_invoice'",
            // A final invoice deducts an advance — unless it could not be decided which (failed).
            'final' => "kind <> 'final_invoice' or advance_document_id is not null or state in ('failed','abandoned')",
            'issued' => "(state = 'issued') = (number is not null and external_id is not null and issued_at is not null) and (state <> 'issued' or net_minor is not null)",
            'failed' => "(state in ('failed','abandoned')) = (last_error_code is not null) or state = 'pending'",
            'error_code' => "last_error_code is null or last_error_code in ({$errors})",
            'attempts' => 'attempts >= 0',
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("alter table merchant_fiscal_documents add constraint merchant_fiscal_documents_{$name}_check check ({$expression})");
        }

        DB::statement("alter table merchant_fiscal_buyers add constraint merchant_fiscal_buyers_country_check check (country ~ '^[A-Z]{2}\$')");

        // What a document states does not move after the insert.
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
                    or new.fulfilment_date is distinct from old.fulfilment_date then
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
        DB::statement('create trigger merchant_fiscal_documents_freeze before update on merchant_fiscal_documents
            for each row execute function merchant_fiscal_documents_freeze()');

        // No delete on the documents: retention is ten years. The guest's details are
        // the one exception (GDPR art. 17: forgetting a guest deletes them; the issued
        // document keeps its own `buyer` snapshot for the retention).
        foreach (['merchant_fiscal_documents' => ['select', 'insert', 'update'], 'merchant_fiscal_buyers' => ['select', 'insert', 'update', 'delete']] as $table => $privileges) {
            TenantPolicy::apply($table, $privileges);
            ModePolicy::apply($table);
        }
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists merchant_fiscal_documents_freeze on merchant_fiscal_documents');
        DB::statement('drop function if exists merchant_fiscal_documents_freeze()');
        Schema::dropIfExists('merchant_fiscal_documents');
        Schema::dropIfExists('merchant_fiscal_buyers');
    }

    private function sameMode(string $child, string $column, string $parent): void
    {
        DB::statement("alter table {$child} add constraint {$child}_{$column}_same_mode
            foreign key (tenant_id, livemode, {$column}) references {$parent} (tenant_id, livemode, id) on delete restrict");
    }
};
