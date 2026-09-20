<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A fifth attempt outcome: the conflict.
 *
 * `skipped` is not a neutral word in this table. Its own branch says what it
 * means — nothing was asked because there was nothing to ask WITH — and it
 * acts on that: it parks the process on the customer and emails them
 * `no_payment_method`.
 *
 * A credit note landing while a payment was in flight is the opposite
 * situation. The customer's card is perfect; WE issued the credit note, and
 * until somebody cancels that payment there is no figure we could ask for.
 * Recording it as `skipped` told the customer to go and fix the one thing
 * that was not broken, and published a `dunning.customer_action_required`
 * webhook carrying `no_payment_method` across the trust boundary to an app
 * that builds a screen out of it. The second reviewer reproduced that with a
 * usable card on file.
 *
 * So it gets its own name. What it keeps from `skipped`: no rung of the
 * schedule is burned, because nobody's card was asked. What it does not keep:
 * the message to the customer, and the dead end — a conflicted attempt stays
 * `active` and comes round again, so the remainder, which the customer does
 * still owe, is chased the moment a person resolves the conflict. Nothing
 * else would ever have woken it: only a fresh `payment.failed` moves a
 * process out of `awaiting_customer`, and cancelling a payment does not
 * produce one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table dunning_attempts drop constraint dunning_attempts_outcome_allowed');

        DB::statement(
            "alter table dunning_attempts add constraint dunning_attempts_outcome_allowed
             check (outcome in ('succeeded', 'failed', 'skipped', 'deferred', 'conflicted'))"
        );
    }

    /**
     * NOTHING IS DELETED, and the narrower constraint comes back NOT VALID.
     *
     * The first version of this deleted the `conflicted` rows before
     * narrowing the check, and it was wrong twice over.
     *
     * It deleted from an APPEND-ONLY table. `dunning_attempts` is granted
     * `select` and `insert` and nothing else, and the migration that created
     * it says why in one line: *an attempt that was made cannot become an
     * attempt that was not*. A rollback is not a reason to forget that
     * somebody's card was not asked on a particular day.
     *
     * And it only worked because our migration role happens to be a
     * superuser. The table carries FORCE row level security, a migration
     * binds no tenant, and the policy's USING clause therefore matches
     * nothing: on a deployment whose migration role is an ordinary owner the
     * DELETE removes zero rows — silently — and the narrower CHECK then fails
     * loudly on the very rows the DELETE was written to remove. CI could
     * never catch it: our role is a superuser and `migrate:refresh` runs on an
     * empty table, where the delete is a no-op either way. The second reviewer
     * measured both halves against a non-superuser role.
     *
     * NOT VALID gives the honest rollback: no new attempt may be recorded as
     * conflicted, and the ones that already were stay in the history where
     * they belong. (While rolled back, updating one of those existing rows
     * would fail the unvalidated check — Postgres tests the new row version
     * either way. This table is insert-only, so only a future migration doing
     * a bulk UPDATE could meet it, and it would meet it loudly.)
     */
    public function down(): void
    {
        DB::statement('alter table dunning_attempts drop constraint dunning_attempts_outcome_allowed');

        DB::statement(
            "alter table dunning_attempts add constraint dunning_attempts_outcome_allowed
             check (outcome in ('succeeded', 'failed', 'skipped', 'deferred')) not valid"
        );
    }
};
