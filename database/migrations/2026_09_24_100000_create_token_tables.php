<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tokens: the unit of account where usage is discrete and countable
 * (specifikáció 16).
 *
 * The shape follows from one sentence in the specification — "the same key
 * twice must not deduct twice, and this is the most important rule in the
 * module". So the key is a unique index, not a check in application code: a
 * signature service retrying a webhook, two workers picking up the same
 * envelope, a client that resends on timeout — all of them arrive as a second
 * INSERT, and only the database can refuse it without a race.
 *
 * `token_transactions` is the truth and is append-only by grant. The balance on
 * the wallet is a materialised sum of it, kept in the same transaction, and a
 * randomised test proves the two agree over two hundred movements, and a
 * second one proves the allocations agree with them. Storing
 * only the sum would make "why is my balance 47" unanswerable; storing only the
 * rows would make every balance check a full scan.
 *
 * These rows have NO retention window, and that is a decision rather than an
 * omission: the balance is derived from them, so deleting the old ones changes
 * what the customer has. Ending them needs compaction — an opening-balance row
 * that carries the sum of what was removed — and that is a design with its own
 * risks (a compaction that runs twice, or against a concurrent consumption,
 * silently changes a balance). HUMAN-QUEUE #54 carries it. Until then the
 * customer's deletion request is served by the cascade from `customers`.
 *
 * Expiry is FIFO, which needs to know which purchase a consumption drew from —
 * `token_allocations` records exactly that, also append-only. Without it,
 * expiring "the oldest tokens" is a guess: the rows say how many were bought
 * and how many were used, not which of them are gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('token_wallets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('customer_id');
            // Which product's tokens these are. A ventSign token is not a
            // ventStudio token, and one balance for both would let a customer
            // spend signatures on storage.
            $table->string('product_key', 120);
            // The materialised balance. Derived from the transactions, kept
            // with them, and checked against them by a randomised test.
            $table->bigInteger('balance')->default(0);
            // Zero means no overdraft, which is the default: a consumption at
            // zero balance is refused and the calling app decides what to do.
            $table->bigInteger('overdraft_limit')->default(0);
            $table->bigInteger('low_balance_threshold')->nullable();
            // Whether the last crossing of the threshold has been announced.
            // Without it every consumption below the line would raise the
            // alarm again, and the customer would learn to ignore it.
            $table->boolean('low_balance_announced')->default(false);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'customer_id', 'product_key']);
            $table->unique(['tenant_id', 'id']);
        });

        DB::statement(
            'alter table token_wallets add constraint token_wallets_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete cascade'
        );
        // An overdraft limit is a depth, not a direction.
        DB::statement(
            'alter table token_wallets add constraint token_wallets_overdraft_not_negative
             check (overdraft_limit >= 0)'
        );
        // The balance may only go as far below zero as the wallet allows. The
        // application refuses first with a message the caller can act on; this
        // is what makes it true even when the application is wrong.
        DB::statement(
            'alter table token_wallets add constraint token_wallets_balance_within_overdraft
             check (balance >= -overdraft_limit)'
        );
        DB::statement(
            'alter table token_wallets add constraint token_wallets_threshold_not_negative
             check (low_balance_threshold is null or low_balance_threshold >= 0)'
        );

        Schema::create('token_transactions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('wallet_id');
            // Signed: a purchase is positive, a consumption negative. Two
            // columns would let a row be both, and a sum would have to know
            // which one to trust.
            $table->bigInteger('amount');
            $table->string('kind', 20);
            /*
             * The caller's own idea of what was paid for — `ventsign:envelope_9f3a`.
             *
             * Unique per tenant, and that index is the most important line in
             * this migration: it is what makes a retried webhook, a duplicated
             * job and a client timeout cost one token instead of three.
             */
            $table->string('consumption_key', 190)->nullable();
            // When this lot expires, for purchases that expire at all.
            $table->timestampTz('expires_at')->nullable();
            $table->string('reference', 190)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'wallet_id']);
            $table->unique(['tenant_id', 'id']);
        });

        /*
         * The order the movements were written in.
         *
         * FIFO needs it, and `created_at` cannot provide it: `timestampsTz()`
         * means precision zero, so two purchases in the same second are tied —
         * and under a frozen clock, or inside one request, they always are.
         * The id is no help either, because `Str::uuid()` is random: ordering
         * by it is deterministic and meaningless, and "the oldest tokens
         * expire" would mean "whichever uuid sorts first".
         *
         * The fourth table in this project to need this. The pattern is the
         * lesson: a timestamp answers WHEN, never IN WHAT ORDER.
         */
        DB::statement('create sequence token_transactions_sequence_seq as bigint');
        DB::statement(
            'alter table token_transactions add column sequence bigint not null
             default nextval(\'token_transactions_sequence_seq\')'
        );
        DB::statement('alter sequence token_transactions_sequence_seq owned by token_transactions.sequence');
        DB::statement(
            'alter table token_transactions add constraint token_transactions_sequence_unique unique (sequence)'
        );

        DB::statement(
            'alter table token_transactions add constraint token_transactions_wallet_same_tenant
             foreign key (tenant_id, wallet_id) references token_wallets (tenant_id, id) on delete cascade'
        );
        DB::statement(
            "alter table token_transactions add constraint token_transactions_kind_allowed
             check (kind in ('purchase', 'consumption', 'expiry', 'adjustment', 'refund'))"
        );
        // Specifikáció 16.1. Partial, because only a consumption carries one —
        // and two consumptions with no key are two different uses, not a
        // duplicate.
        DB::statement(
            'create unique index token_transactions_one_per_consumption_key on token_transactions
             (tenant_id, consumption_key) where consumption_key is not null'
        );
        // A purchase adds, a consumption and an expiry take away. A row whose
        // sign disagrees with its kind is a row that reads as its opposite in
        // every report.
        DB::statement(
            "alter table token_transactions add constraint token_transactions_sign_matches_kind
             check (
                (kind = 'purchase' and amount > 0)
                or (kind in ('consumption', 'expiry') and amount < 0)
                or (kind in ('adjustment', 'refund'))
             )"
        );
        // Only a purchase can expire: it is the only kind that puts tokens
        // into the wallet with a life of their own.
        DB::statement(
            "alter table token_transactions add constraint token_transactions_only_purchases_expire
             check (expires_at is null or kind = 'purchase')"
        );

        Schema::create('token_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            // Which consumption (or expiry) took them.
            $table->uuid('transaction_id');
            // And which purchase they came from. This pair is what makes FIFO
            // expiry a fact rather than an estimate.
            $table->uuid('lot_id');
            $table->bigInteger('amount');
            $table->timestampsTz();

            $table->index(['tenant_id', 'lot_id']);
            $table->unique(['tenant_id', 'id']);
        });

        DB::statement(
            'alter table token_allocations add constraint token_allocations_transaction_same_tenant
             foreign key (tenant_id, transaction_id) references token_transactions (tenant_id, id) on delete cascade'
        );
        DB::statement(
            'alter table token_allocations add constraint token_allocations_lot_same_tenant
             foreign key (tenant_id, lot_id) references token_transactions (tenant_id, id) on delete cascade'
        );
        DB::statement(
            'alter table token_allocations add constraint token_allocations_amount_positive
             check (amount > 0)'
        );
        // One allocation per pair: a consumption draws from a lot once, for a
        // quantity. Two rows for the same pair would double-count the draw and
        // make the lot look emptier than it is.
        DB::statement(
            'create unique index token_allocations_one_per_pair on token_allocations
             (tenant_id, transaction_id, lot_id)'
        );

        $role = (string) Config::get('ventpay.tenancy.app_role');
        DB::statement("grant usage, select on sequence token_transactions_sequence_seq to {$role}");

        TenantPolicy::apply('token_wallets', ['select', 'insert', 'update']);
        // The movements are the record. A balance that can be edited is a
        // balance nobody can defend.
        TenantPolicy::apply('token_transactions', ['select', 'insert']);
        TenantPolicy::apply('token_allocations', ['select', 'insert']);
    }

    public function down(): void
    {
        DB::statement('drop sequence if exists token_transactions_sequence_seq cascade');
        Schema::dropIfExists('token_allocations');
        Schema::dropIfExists('token_transactions');
        Schema::dropIfExists('token_wallets');
    }
};
