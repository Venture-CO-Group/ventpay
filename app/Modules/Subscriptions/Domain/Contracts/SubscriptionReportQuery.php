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
     * @return list<RecurringCharge>
     */
    public function recurringCharges(): array;

    /**
     * How many subscriptions sit in each state right now.
     *
     * @return array<string, int> state value → count, every state present
     */
    public function countsByState(): array;

    /**
     * Subscriptions that entered a billable state in the window.
     */
    public function startedBetween(Carbon $from, Carbon $to): int;

    /**
     * Subscriptions that ended in the window — churn's numerator.
     */
    public function endedBetween(Carbon $from, Carbon $to): int;
}
