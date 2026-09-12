<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The internal billing document (specifikáció 10) and the run that produces it.
 *
 * Not an invoice: the fiscal document is Számlázz.hu's to issue, and this is
 * what we decide the amounts on. The two are separate on purpose — a number
 * we can recompute and a number a tax authority has seen are different kinds
 * of thing.
 *
 * Most of what makes this safe is here rather than in PHP. The billing run is
 * a job that can be killed halfway and started again, so the guarantee that
 * it produces one document per subscription per period has to survive a
 * process dying mid-write. That is a unique index, not a check in the code
 * that reads before it writes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            // What the run was for, not when it happened to start: two runs
            // scheduled for the same hour are the same run, and one of them
            // should find the work already done.
            $table->timestampTz('scheduled_for');
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->unsignedInteger('selected_count')->default(0);
            $table->unsignedInteger('processed_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->timestampsTz();

            $table->index(['tenant_id', 'scheduled_for']);
        });

        // One run per tenant per scheduled hour. The scheduler is at-least-once
        // — a restarted worker, an overlapping cron — and without this two
        // runs would both select the same subscriptions and race on every one
        // of them.
        DB::statement(
            'create unique index billing_runs_one_per_schedule
             on billing_runs (tenant_id, scheduled_for)'
        );

        // The composite key every cross-table reference goes through: a
        // foreign key on (tenant_id, id) is what makes a row from another
        // tenant unreferenceable, rather than merely unreadable.
        DB::statement(
            'alter table billing_runs add constraint billing_runs_tenant_id_unique unique (tenant_id, id)'
        );

        TenantPolicy::apply('billing_runs');

        Schema::create('billing_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignUuid('customer_id')->constrained('customers')->restrictOnDelete();
            $table->uuid('billing_run_id')->nullable();
            $table->string('status', 20);
            $table->char('currency', 3);
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            // Money in minor units, never decimal. Signed because a discount
            // line is negative and the subtotal after it can be too.
            $table->bigInteger('subtotal_minor')->default(0);
            $table->bigInteger('discount_minor')->default(0);
            $table->bigInteger('tax_minor')->default(0);
            $table->bigInteger('total_minor')->default(0);
            $table->timestampTz('finalized_at')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->uuid('voids_document_id')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'subscription_id']);
            $table->index(['tenant_id', 'status']);
        });

        // Specifikáció 10.1, and the reason the run can be restarted at any
        // point: if a document exists for this subscription and period, the
        // run skips it. The index is what makes "exists" a fact rather than a
        // race.
        DB::statement(
            'alter table billing_documents
             add constraint billing_documents_one_per_period unique (subscription_id, period_start)'
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_status_known
             check (status in ('.$this->values(['draft', 'open', 'paid', 'void', 'uncollectible']).'))'
        );

        // A document that says it is finalised has to carry the moment, and a
        // draft must not. The amounts freeze at that moment (specifikáció
        // 10.2), so "when" is not decoration.
        //
        // `void` is deliberately outside both halves: the diagram in 10.2 has
        // an edge from draft to void as well as from open, so a voided
        // document may or may not have been finalised first, and which one it
        // was is exactly what `finalized_at` records.
        DB::statement(
            "alter table billing_documents add constraint billing_documents_finalized_consistently
             check (
                 (status = 'draft' and finalized_at is null)
                 or status = 'void'
                 or (status in ('open', 'paid', 'uncollectible') and finalized_at is not null)
             )"
        );

        DB::statement(
            "alter table billing_documents add constraint billing_documents_voided_consistently
             check ((status = 'void') = (voided_at is not null))"
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_period_forward
             check (period_end > period_start)'
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_discount_not_positive
             check (discount_minor <= 0)'
        );

        // The head has to add up. M3 writes tax into a draft, and without this
        // nothing makes the total follow it — and the finalising freeze would
        // then close a wrong number in for good.
        DB::statement(
            'alter table billing_documents add constraint billing_documents_total_adds_up
             check (total_minor = subtotal_minor + discount_minor + tax_minor)'
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_same_tenant
             foreign key (tenant_id, subscription_id) references subscriptions (tenant_id, id)'
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id)'
        );

        DB::statement(
            // SET NULL on the run column only — Postgres 15 and later take a
            // column list, and without one a composite SET NULL nulls the
            // tenant as well, which is NOT NULL and would fail the prune
            // instead of the restriction it replaced.
            //
            // SET NULL rather than RESTRICT because the run log is operational
            // and has a retention rule, while the document is fiscal and kept
            // for years. Left restricting, a run that raised anything could
            // never be pruned, and the retention rule would be unenforceable
            // exactly when it mattered.
            'alter table billing_documents add constraint billing_documents_run_same_tenant
             foreign key (tenant_id, billing_run_id) references billing_runs (tenant_id, id)
             on delete set null (billing_run_id)'
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_tenant_id_unique unique (tenant_id, id)'
        );

        DB::statement(
            'alter table billing_documents add constraint billing_documents_voids_same_tenant
             foreign key (tenant_id, voids_document_id) references billing_documents (tenant_id, id)'
        );

        // No delete. The freeze trigger covers UPDATE, and without this a
        // finalised financial document could simply be removed — taking its
        // lines with it through the cascade, leaving nothing at all. The
        // ledger, the audit log and the subscription events all get their
        // immutability the same way: by not holding the privilege.
        TenantPolicy::apply('billing_documents', ['select', 'insert', 'update']);

        Schema::create('billing_document_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('billing_document_id');
            $table->unsignedInteger('line_number');
            $table->string('kind', 30);
            $table->unsignedBigInteger('quantity')->default(1);
            $table->bigInteger('unit_amount_minor');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            // M3 fills these in; the columns exist now so that finalising a
            // document is one write rather than a later migration of live
            // rows.
            $table->uuid('tax_rate_id')->nullable();
            $table->bigInteger('tax_amount_minor')->default(0);
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            // The day whose tax rate applies. Different for a proration credit
            // and its charge, and that difference is the point (spec 9.2).
            $table->timestampTz('tax_point_at');
            $table->uuid('plan_version_id')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'billing_document_id']);
        });

        DB::statement(
            'alter table billing_document_lines
             add constraint billing_document_lines_numbered unique (billing_document_id, line_number)'
        );

        DB::statement(
            'alter table billing_document_lines add constraint billing_document_lines_kind_known
             check (kind in ('.$this->values([
                'subscription', 'proration_credit', 'proration_debit', 'usage', 'one_time', 'discount',
            ]).'))'
        );

        DB::statement(
            'alter table billing_document_lines add constraint billing_document_lines_quantity_positive
             check (quantity >= 1)'
        );

        // A line has to add up too. The invoicer multiplies the unit price by
        // the quantity, so a line whose amount is not that product is a line
        // that will be re-priced by somebody else's arithmetic.
        DB::statement(
            'alter table billing_document_lines add constraint billing_document_lines_amount_adds_up
             check (amount_minor = unit_amount_minor * quantity)'
        );

        // And in the document's currency. Money::plus() refuses to mix them in
        // PHP; this is the same refusal for everything that is not PHP.
        DB::statement(
            'alter table billing_documents add constraint billing_documents_id_currency_unique
             unique (id, currency)'
        );

        DB::statement(
            'alter table billing_document_lines add constraint billing_document_lines_same_currency
             foreign key (billing_document_id, currency) references billing_documents (id, currency)'
        );

        DB::statement(
            'alter table billing_document_lines add constraint billing_document_lines_document_same_tenant
             foreign key (tenant_id, billing_document_id) references billing_documents (tenant_id, id)
             on delete cascade'
        );

        // Nor here. A line of a finalised document is refused by the trigger;
        // a line of a draft has no reason to be deleted either, because a
        // draft is written once by the run that raises it.
        TenantPolicy::apply('billing_document_lines', ['select', 'insert', 'update']);

        Schema::create('billing_run_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('billing_run_id');
            $table->foreignUuid('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->uuid('billing_document_id')->nullable();
            $table->string('status', 20);
            // The class, never the message: a QueryException's carries the
            // statement with its bindings interpolated.
            $table->string('last_error', 120)->nullable();
            // Why nothing was raised. A skipped item that served nothing and
            // one that served a month somebody will never be billed for look
            // identical without it, and the second is money.
            $table->string('skip_reason', 60)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'billing_run_id', 'status']);
        });

        // The run's own ledger of what it has done. One row per subscription
        // per run, so a restart reads what is left rather than starting over
        // — and cannot pick the same subscription twice.
        DB::statement(
            'alter table billing_run_items
             add constraint billing_run_items_one_per_subscription unique (billing_run_id, subscription_id)'
        );

        DB::statement(
            'alter table billing_run_items add constraint billing_run_items_status_known
             check (status in ('.$this->values(['pending', 'done', 'skipped', 'failed']).'))'
        );

        DB::statement(
            'alter table billing_run_items add constraint billing_run_items_run_same_tenant
             foreign key (tenant_id, billing_run_id) references billing_runs (tenant_id, id) on delete cascade'
        );

        TenantPolicy::apply('billing_run_items');
    }

    /**
     * A CHECK constraint is DDL, and DDL takes no bound parameters. These are
     * fixed vocabularies rather than input, but they are still built through a
     * gate: a value that is not a plain lower-case word never reaches the
     * statement, so nobody can later widen this list into an injection by
     * adding a case with a quote in it.
     *
     * @param  list<string>  $values
     */
    private function values(array $values): string
    {
        foreach ($values as $value) {
            if (preg_match('/^[a-z_]+$/', $value) !== 1) {
                throw new RuntimeException("Refusing to build a CHECK constraint from '{$value}'.");
            }
        }

        return "'".implode("', '", $values)."'";
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_run_items');
        Schema::dropIfExists('billing_document_lines');
        Schema::dropIfExists('billing_documents');
        Schema::dropIfExists('billing_runs');
    }
};
