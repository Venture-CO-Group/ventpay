<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * HUMAN-QUEUE #92 (a): `disputes.reason` gets a closed vocabulary.
 *
 * The column held Stripe's own word for a dispute's reason — `fraudulent`,
 * `product_not_received` — free text, with no mapping layer between the
 * provider and the database the way a payment's decline code already has
 * one (`GatewayFailure`). `DisputeReason` (Payments Domain) and
 * `StripeDisputeReasonMapper` are that layer now; every WRITE from here on
 * goes through `DisputeReason::value`, never a raw provider string.
 *
 * The backfill is close to a no-op: `DisputeReason`'s own case values were
 * chosen to read the same as Stripe's, because a dispute reason — unlike a
 * decline code — is a card network's own chargeback reason CATEGORY, not
 * Stripe's invention (see the enum's docblock). What this UPDATE actually
 * does is give every value NOT in that closed set — a future Stripe
 * addition, a hand-edited row, sandbox noise from before this migration —
 * the same `other` a live mapper would answer with, so the CHECK below can
 * be added at all.
 *
 * NOT VALID, then VALIDATE, matching this repo's other late CHECKs on an
 * existing table (`billing_documents_written_off_consistently`,
 * `fiscal_documents_reopened_after_created`).
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const KNOWN_REASONS = [
        'fraudulent', 'duplicate', 'product_not_received', 'product_unacceptable',
        'subscription_canceled', 'unrecognized', 'credit_not_processed', 'customer_initiated',
        'insufficient_funds', 'incorrect_account_details', 'bank_cannot_process',
        'debit_not_authorized', 'check_returned', 'general', 'other',
    ];

    public function up(): void
    {
        $list = $this->knownReasonsList();

        $this->backfill($list);

        DB::statement(
            "alter table disputes add constraint disputes_reason_known
             check (reason is null or reason in ({$list})) not valid"
        );

        DB::statement('alter table disputes validate constraint disputes_reason_known');
    }

    /**
     * Its own method, not inlined into `up()` (PR #91 review NIT b): a test
     * that wants to run the REAL `backfill()` — rather than re-implementing
     * its RLS-toggle mechanism — needs the exact same `$list` `up()` itself
     * builds, and reflection can reach a private method but not a local
     * variable inside one.
     *
     * Not bound parameters: Postgres cannot infer a type for a placeholder
     * sitting inside a CHECK constraint's own definition (SQLSTATE 42P18,
     * measured). Every value here is a literal this class hardcodes — never
     * user input — so building the list textually carries no injection
     * risk.
     */
    private function knownReasonsList(): string
    {
        return implode(', ', array_map(fn (string $reason): string => "'{$reason}'", self::KNOWN_REASONS));
    }

    /**
     * The backfill, run where row level security cannot hide it (PR #91
     * review S5).
     *
     * `disputes` is under FORCE ROW LEVEL SECURITY, which binds the owner
     * too, and a migration binds no session tenant: a plain UPDATE would
     * touch NO row on any deployment whose owner is not a superuser —
     * silently, exactly the failure mode `2026_09_28_100000` (usage
     * reference digests) and `2026_10_23_100000` (paid amounts) already
     * name and both work around the same way. Dev and CI never show it
     * (their owner has BYPASSRLS), so FORCE is lifted for the length of
     * this write and restored in `finally`, whether the update succeeds or
     * throws.
     */
    private function backfill(string $list): void
    {
        try {
            DB::statement('alter table disputes no force row level security');
        } catch (QueryException $exception) {
            throw new RuntimeException(
                'Cannot backfill disputes.reason: row level security hides part of the table from this '
                .'role, so the update would silently touch nothing. Run this migration as the table '
                .'owner. ('.$exception->getMessage().')'
            );
        }

        try {
            DB::statement("update disputes set reason = 'other' where reason is not null and reason not in ({$list})");
        } finally {
            DB::statement('alter table disputes force row level security');
        }
    }

    public function down(): void
    {
        DB::statement('alter table disputes drop constraint disputes_reason_known');
    }
};
