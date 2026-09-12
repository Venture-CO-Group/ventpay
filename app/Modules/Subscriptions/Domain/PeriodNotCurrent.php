<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The moment being prorated falls outside the subscription's current period.
 *
 * That is a state problem, not a request problem: the renewal sweep is behind,
 * or the subscription is past due and has not rolled forward. Answering "one
 * of your parameters is not usable" sends the caller looking in the wrong
 * place.
 *
 * It lives here rather than in Billing because the period is the
 * subscription's: both the planner that reads it and the change that writes
 * one have to refuse the same situation, and two exceptions meaning the same
 * thing is how the two answers drift apart.
 */
final class PeriodNotCurrent extends RuntimeException implements Conflict
{
    public function __construct(Carbon $start, Carbon $end)
    {
        parent::__construct(
            "The subscription's current period ({$start->toIso8601String()} — {$end->toIso8601String()}) "
            .'does not contain the moment being prorated.'
        );
    }

    public function problemType(): string
    {
        return 'period-not-current';
    }
}
