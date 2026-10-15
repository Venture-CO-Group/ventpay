<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Contracts;

use App\Modules\Subscriptions\Domain\Query\RecurringCharge;
use Illuminate\Support\Carbon;

/**
 * What reporting may ask the subscriptions module (specifikáció 18.1).
 *
 * A Query object rather than a raw table read: `ModuleTableAccessTest` forbids
 * the second, and for a reason the reporting module is the likeliest to
 * forget — a raw read gets the columns but not the meaning. Which states count
 * as revenue is a decision this module owns; a `where state = 'active'` in a
 * report is that decision made twice, in two places, silently diverging.
 */
interface SubscriptionReportQuery
{
    /**
     * The charge lines of every subscription in a state that carries money.
     *
     * Streamed, not returned as one array. A large tenant has hundreds of
     * thousands of items, and materialising them all — plus a price object
     * each — reaches the memory limit inside one request. That is not an
     * exception a caller can handle: it kills the worker, on the machine and
     * the database the payment path uses. A generator holds one chunk.
     *
     * The stream is NOT a snapshot, and that is a decision. Each chunk is its
     * own statement and so its own view of the table: a plan change during a
     * long read deletes one item row and writes another with a fresh id, and
     * depending on where those ids fall relative to the cursor the same
     * subscription can be counted twice — old price and new — or not at all.
     * Holding a repeatable-read snapshot open would fix it and would keep a
     * long transaction open on the database the payment path shares, blocking
     * vacuum for the length of an export. The figures here are explicitly
     * provisional and are refreshed continuously; a stalled payment path is
     * not recoverable by refreshing.
     *
     * @return iterable<RecurringCharge>
     */
    public function recurringCharges(): iterable;

    /**
     * How many subscriptions sit in each state right now.
     *
     * @return array<string, int> state value → count, every state present
     */
    public function countsByState(): array;

    /**
     * How many subscriptions were carrying revenue JUST BEFORE a moment.
     *
     * Read from the event log, not reconstructed by arithmetic. The first
     * version subtracted this window's arrivals from today's count, which
     * mixed two populations — arrivals counted every state, the base counted
     * only the paying ones — and made the churn denominator smallest exactly
     * in the months with the most trials. For a window in the past it was
     * worse than approximate: it described no moment at all.
     */
    public function payingAt(Carbon $moment): int;

    /**
     * Subscriptions that entered a revenue-carrying state during the window.
     *
     * Movement, not population: a subscription that churned and came back
     * counts in both directions, which is what the word means.
     */
    public function startedBetween(Carbon $from, Carbon $to): int;

    /**
     * Subscriptions that left a revenue-carrying state during the window —
     * churn's numerator.
     */
    public function endedBetween(Carbon $from, Carbon $to): int;

    /**
     * The recurring charges of the subscriptions that crossed INTO (or OUT
     * OF) the paying states inside `[$from, $to)` — the items of the same
     * subscriptions `startedBetween` / `endedBetween` count. Valued by the
     * caller at the CURRENT prices: the lifecycle events record states, not
     * amounts, so a historical price is not something this can return.
     *
     * @return iterable<RecurringCharge>
     */
    public function chargesCrossing(Carbon $from, Carbon $to, bool $into): iterable;
}
