<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A credit note is a row, not an increment.
 *
 * The first version of this packet kept only running totals on the document,
 * which made the third prohibition unsatisfiable: an operation that writes
 * state and takes no idempotency key. A double-submitted admin form, a
 * retried job, a command run twice by an operator who did not see the first
 * one finish — each of those issued a second credit note, and the only thing
 * standing in the way was the uncredited remainder.
 *
 * With a row per credit the key has somewhere to live, and the running totals
 * on the document stay as what they always were: the accumulator the limit
 * check reads under the lock, and the two columns the CHECK constraints bound.
 *
 * THE SPLIT IS STORED AS TWO AMOUNTS, not derived on read. The ledger mapping
 * takes two amounts because a document can in principle be part paid, and the
 * day the payment side can say how much was actually collected, this table is
 * where the better split lands — a stored figure can be corrected by a later
 * row, a derived one silently changes the past.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_document_credits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('billing_document_id');

            // Gross, and its apportioned tax content — the two figures the
            // event carries. Integer minor units beside a currency, never a
            // fixed-point column.
            $table->bigInteger('amount_minor');
            $table->bigInteger('tax_minor');
            // The two counter-accounts, as amounts. Their sum is the gross,
            // enforced below, which is the same invariant the mapper's balance
            // check proves on the entry.
            $table->bigInteger('receivable_relief_minor');
            $table->bigInteger('refund_due_minor');
            $table->char('currency', 3);

            // Why, in the operator's own words. Kept for the same reason the
            // void and write-off reasons are.
            $table->text('reason');

            // The third prohibition. Derived from the caller's own operation,
            // never random: a retry has to carry the same key, or it is not a
            // retry.
            $table->string('idempotency_key', 190);

            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            // One credit note per operation, per document. Scoped to the
            // document rather than the tenant: two documents corrected in the
            // same operation are two credit notes, and a key that collided
            // across documents would silently swallow the second.
            $table->unique(
                ['tenant_id', 'billing_document_id', 'idempotency_key'],
                'billing_document_credits_one_per_operation'
            );

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'billing_document_id'])
                ->references(['tenant_id', 'id'])
                ->on('billing_documents')
                ->restrictOnDelete();

            $table->index(['tenant_id', 'billing_document_id'], 'billing_document_credits_by_document');
        });

        DB::statement(
            'alter table billing_document_credits add constraint billing_document_credits_amount_is_positive
             check (amount_minor > 0)'
        );

        DB::statement(
            'alter table billing_document_credits add constraint billing_document_credits_tax_within_amount
             check (tax_minor >= 0 and tax_minor <= amount_minor)'
        );

        // The split adds up. Stated here as well as in the mapper, because the
        // mapper only sees the event: a row written by a later migration, a
        // console script or a repair would never pass through it.
        DB::statement(
            'alter table billing_document_credits add constraint billing_document_credits_split_adds_up
             check (receivable_relief_minor >= 0 and refund_due_minor >= 0
                and receivable_relief_minor + refund_due_minor = amount_minor)'
        );

        TenantPolicy::apply('billing_document_credits', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_document_credits');
    }
};
