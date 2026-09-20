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

    public function down(): void
    {
        // The rows first, and only ours. A `down()` that left them would fail
        // on the narrower constraint, and one that deleted everything would
        // take the history with it.
        DB::table('dunning_attempts')->where('outcome', 'conflicted')->delete();

        DB::statement('alter table dunning_attempts drop constraint dunning_attempts_outcome_allowed');

        DB::statement(
            "alter table dunning_attempts add constraint dunning_attempts_outcome_allowed
             check (outcome in ('succeeded', 'failed', 'skipped', 'deferred'))"
        );
    }
};
