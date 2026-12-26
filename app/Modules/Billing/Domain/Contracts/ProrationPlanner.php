<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\Proration\PeriodFigures;
use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Period;
use Illuminate\Support\Carbon;

/**
 * What a mid-period change costs — before it happens, and after.
 *
 * Both questions go through this one object, because the specification's
 * requirement is that the preview and the invoice cannot disagree. Two code
 * paths agree until the day they do not, and the customer will have been shown
 * whichever was cheaper.
 */
interface ProrationPlanner
{
    /**
     * What changing to this plan version right now would cost.
     *
     * Refuses a paused subscription (`SubscriptionPaused`), the same way
     * changeNow() does — a preview that prices a change the writer would
     * reject is the one a customer acts on.
     */
    public function preview(string $subscriptionId, string $planVersionId, ?int $quantity = null): ProrationResult;

    /**
     * The same figures for a change that has already been recorded — read
     * back from the subscription's phases, which is what the billing run will
     * do when it makes the document.
     */
    public function forRecordedChange(string $subscriptionId, ?Period $period = null): ProrationResult;

    /**
     * The proration for the period the last recorded change actually fell in.
     *
     * A caller that writes a change and then reads it back cannot simply ask
     * about "the current period": the subscription may have rolled forward
     * between the two, and the answer would then be about the period after
     * the one the change is in — an empty line list, on a response reporting
     * a change that just cost money.
     *
     * The moment comes from the phase that was written, not from the
     * caller's clock. A clock read before the call is always a little earlier
     * than the phase, and a period boundary falling in that gap put the
     * answer on the wrong side of it.
     */
    public function forLastRecordedChange(string $subscriptionId): ProrationResult;

    /**
     * Whether a discount will change what this subscription is actually
     * charged.
     *
     * Proration is computed from the catalogue's list price, because
     * specifikáció 10.3 puts the discount on its own document line rather
     * than into the unit price — composing the two is the billing run's job,
     * and until M1.4 there is nowhere to get the composed figure from.
     *
     * A boolean rather than a count, deliberately: a number invites a
     * consumer to do the arithmetic itself, and there is no endpoint that
     * would let it do so correctly. This says only "do not present these
     * amounts as the sum due", which is the whole of what M1.3 can honestly
     * promise — and /v1 freezes, so a count could never later become the
     * structure the real answer needs.
     */
    public function discountsApply(string $subscriptionId): bool;

    /**
     * The result's TAX-FREE net and its GROSS total (M7.4; `period_total`, HUMAN-QUEUE #179 f).
     *
     * Both come from the document's own calculator (one rounding per group): the net is the
     * sum of the lines less the tax inside the gross-priced ones, the total is that net plus
     * all of the document's tax. Without a gross line the net is the plain sum and no tax is
     * asked for it; the total always needs the tax decision.
     */
    public function periodFigures(string $subscriptionId, ProrationResult $result): PeriodFigures;

    /**
     * The changes recorded in a period that was cut short — the service ended
     * at `$servedEnd`, before `$period` did (M6.5, HUMAN-QUEUE #20). Each
     * change is prorated from its moment to the served end, a day priced from
     * the whole period. `$period` must be a real one, as for
     * `forRecordedChange()`, and `$servedEnd` may not be past what the
     * subscription served. It may be earlier — a pause that started before
     * the end — and the CALLER answers for it being the served end the run
     * closes on (`DatabaseBillingRun::servedEndFor()`).
     */
    public function forServedWindow(string $subscriptionId, Period $period, Carbon $servedEnd): ProrationResult;
}
