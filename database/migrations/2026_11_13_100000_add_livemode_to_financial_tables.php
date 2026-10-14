<?php

declare(strict_types=1);

use App\Support\Database\LivemodePrecondition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Test or live, on the row (ADR 0004, U2a — release A).
 *
 * One `ADD COLUMN livemode boolean NOT NULL DEFAULT false` per table. With a
 * constant default PostgreSQL records the value in the catalogue
 * (`attmissingval`) and rewrites nothing: no UPDATE, no trigger, not one
 * `journal_lines` row touched — which is what the append-only tables require.
 * `false` is true of every existing row because this deployment never ran
 * with PAYMENTS_LIVE on; the precondition checks that rather than assuming it.
 *
 * ONE TABLE PER TRANSACTION (U2a review). Each ADD COLUMN takes a short ACCESS
 * EXCLUSIVE lock; fifty of them in one transaction would hold every table
 * already done until the last one, and invite a deadlock with a request that
 * locks two of them in the other order. Per table, with a 2 s lock timeout and
 * a bounded retry; `if not exists` makes a run that stopped halfway safe to
 * resume.
 *
 * THE TABLE LIST IS FROZEN HERE, not read from config: a table added to the
 * config list later would break a fresh `migrate` at this step (it would not
 * exist yet). The contract test keeps config and schema in step.
 *
 * Nothing reads the column yet: the policy by mode, the session-variable
 * default and the composite keys are U2b (release B).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** Mode-scoped (ADR 0004), plus the attribute tables that lacked the column. */
    private const TABLES = [
        'customers', 'addresses', 'tax_identities', 'customer_billing_profiles', 'fiscal_buyers',
        'subscriptions', 'subscription_items', 'subscription_schedules', 'subscription_phases',
        'subscription_events', 'discounts', 'usage_records', 'usage_reference_digests', 'billing_runs',
        'billing_run_items', 'billing_documents', 'billing_document_lines', 'billing_document_credits',
        'invoice_previews', 'payment_methods', 'mandates', 'payments', 'payment_attempts', 'refunds',
        'disputes', 'checkout_sessions', 'reconciliation_runs', 'reconciliation_items', 'journal_entries',
        'journal_lines', 'accounting_periods', 'dunning_processes', 'dunning_attempts', 'tax_determinations',
        'tax_evidences', 'vies_checks', 'fiscal_documents', 'fiscal_document_attempts', 'token_wallets',
        'token_transactions', 'token_allocations', 'token_compacted_keys', 'entitlement_snapshots', 'payouts',
        'webhook_endpoints', 'webhook_deliveries', 'outbox_events', 'idempotency_keys', 'mail_dispatches',
        'invoicer_accounts', 'service_clients',
    ];

    public function up(): void
    {
        LivemodePrecondition::assert(DB::connection(), Config::get('ventpay.live.payments') === true);

        foreach (self::TABLES as $table) {
            $this->withLockRetry("alter table {$table} add column if not exists livemode boolean not null default false");
        }

        // An audit row may be about neither world (a config change, a sign-in):
        // NULL means "not mode-scoped". Catalogue-only as well.
        $this->withLockRetry('alter table audit_logs add column if not exists livemode boolean');

        // gateway_customers had the column before (it keys its uniques) and
        // keeps it WITHOUT a default: an insert that forgets the mode must
        // still fail there (U2a security review). U2b gives every table the
        // session-variable default.
    }

    public function down(): void
    {
        // Destructive, so refused once any row says live — read past row level
        // security, or the guard would look at nothing (ADR 0004: from the
        // first live row on, the way back is forward).
        $live = LivemodePrecondition::anyLive(DB::connection(), [...self::TABLES, 'audit_logs']);

        if ($live !== null) {
            throw new RuntimeException("Refusing to drop livemode: {$live} holds live rows.");
        }

        $this->withLockRetry('alter table audit_logs drop column if exists livemode');

        foreach (array_reverse(self::TABLES) as $table) {
            $this->withLockRetry("alter table {$table} drop column if exists livemode");
        }
    }

    private function withLockRetry(string $statement): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                DB::transaction(function () use ($statement): void {
                    DB::statement("set local lock_timeout = '2s'");
                    DB::statement($statement);
                });

                return;
            } catch (QueryException $exception) {
                // 55P03 lock_not_available, 40P01 deadlock: wait and try again,
                // a few times; anything else, or the last try, is loud.
                $retryable = in_array($exception->getCode(), ['55P03', '40P01'], true);

                if (! $retryable || $attempt >= 5) {
                    throw $exception;
                }

                usleep($attempt * 500_000);
            }
        }
    }
};
