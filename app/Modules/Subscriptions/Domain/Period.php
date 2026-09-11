<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use Illuminate\Support\Carbon;

/**
 * One billing period, half-open: the start belongs to it, the end does not.
 *
 * Half-open is what makes consecutive periods meet exactly. Inclusive ends
 * leave a second between them — a second nobody bills for, or bills twice,
 * depending which way the next period rounds.
 */
final readonly class Period
{
    public function __construct(
        public Carbon $start,
        public Carbon $end,
    ) {}

    public function contains(Carbon $moment): bool
    {
        return $moment->greaterThanOrEqualTo($this->start) && $moment->lessThan($this->end);
    }

    /**
     * Calendar days in the tenant's own timezone.
     *
     * Not the elapsed hours divided by 24: a period that crosses the spring
     * change is 23 hours short, and `diffInDays` truncates that to one day
     * fewer. Proration multiplies money by this number, so a March period
     * would come out a day cheap every year — in the customer's favour once
     * and against them the other way round in October.
     */
    public function days(string $timezone): int
    {
        $start = $this->start->copy()->setTimezone($timezone)->startOfDay();
        $end = $this->end->copy()->setTimezone($timezone)->startOfDay();

        return (int) round($start->diffInDays($end));
    }
}
