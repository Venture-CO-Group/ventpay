<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use DateTimeZone;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Where one billing period ends and the next begins.
 *
 * Two rules, both from specifikáció 17.3, and both are money:
 *
 * The boundary is computed in the tenant's own timezone and stored in UTC. A
 * subscription that renews at midnight in Budapest renews at 22:00 or 23:00
 * UTC depending on the season; computing in UTC would move the boundary by a
 * day twice a year, and a monthly invoice would carry a day of the wrong
 * month.
 *
 * One consequence of working in local time: on the day the clocks go forward
 * an hour does not exist. A subscription anchored at 02:30 in Budapest has no
 * 02:30 on the last Sunday of March, and its boundary lands at 03:30 that
 * once — forward, never backward, so the period is never shortened and never
 * duplicated. On the autumn change the hour happens twice and the earlier one
 * is taken, for the same reason.
 *
 * The month-end rule anchors on the original day of month, not on the last
 * boundary. A subscription that starts on the 31st bills to the 28th in
 * February and then back to the 31st in March. Anchoring on the previous
 * boundary would leave it on the 28th for ever: the customer pays three days
 * early every month from then on, and over a few years that is a whole period.
 */
final class PeriodCalculator
{
    /** @var list<string> */
    private const INTERVALS = ['day', 'week', 'month', 'year'];

    /**
     * The first period starting at `$start`.
     */
    public function next(Carbon $start, string $interval, int $count, string $timezone): Period
    {
        $this->assertInterval($interval);
        $this->assertCount($count);

        $local = $start->copy()->setTimezone($this->zone($timezone));

        return new Period(
            start: $start->copy()->utc(),
            end: $this->advance($local, $local, $interval, $count)->utc(),
        );
    }

    /**
     * The period after `$period`, measured from the subscription's anchor
     * rather than from the period that just ended.
     */
    public function following(Period $period, Carbon $anchor, string $interval, int $count, string $timezone): Period
    {
        $this->assertInterval($interval);
        $this->assertCount($count);

        $zone = $this->zone($timezone);
        $localEnd = $period->end->copy()->setTimezone($zone);

        return new Period(
            start: $period->end->copy()->utc(),
            end: $this->advance($localEnd, $anchor->copy()->setTimezone($zone), $interval, $count)->utc(),
        );
    }

    /**
     * The period before `$period` — the one that just closed.
     *
     * The billing run invoices the period that is closing, and proration has
     * to be told which window it is measuring. Derived rather than trusted:
     * a caller that hands over a window of its own making gets a plausible
     * answer for a period the subscription never had, and since the caller
     * chooses the window, nothing would notice.
     */
    public function preceding(Period $period, Carbon $anchor, string $interval, int $count, string $timezone): Period
    {
        $this->assertInterval($interval);
        $this->assertCount($count);

        $zone = $this->zone($timezone);
        $localStart = $period->start->copy()->setTimezone($zone);

        return new Period(
            start: $this->retreat($localStart, $anchor->copy()->setTimezone($zone), $interval, $count)->utc(),
            end: $period->start->copy()->utc(),
        );
    }

    /**
     * Advance one interval from `$from`, keeping the anchor's day of month.
     */
    private function advance(Carbon $from, Carbon $anchor, string $interval, int $count): Carbon
    {
        if ($interval === 'day' || $interval === 'week') {
            // No month to overflow, but the anchor's local time still has to
            // come back: across a clock change a daily subscription would
            // otherwise keep the shifted hour for ever, and the comment above
            // promises "that once".
            $advanced = $interval === 'day'
                ? $from->copy()->addDays($count)
                : $from->copy()->addWeeks($count);

            return $advanced->setTimeFrom($anchor);
        }

        $target = $interval === 'month'
            ? $from->copy()->addMonthsNoOverflow($count)
            : $from->copy()->addYearsNoOverflow($count);

        // addMonthsNoOverflow clamps to the end of the shorter month, which is
        // right for February — but the *next* period has to come back to the
        // anchor's day, so the day is taken from the anchor and clamped again.
        $day = min($anchor->day, $target->daysInMonth);

        return $target->setDay($day)->setTimeFrom($anchor);
    }

    /**
     * The mirror of {@see advance()}. Written as its own method rather than
     * as `advance(-$count)`: `addMonthsNoOverflow` clamps to the end of the
     * shorter month, and clamping is not symmetric — going back from 31 March
     * by a month and forward again does not return to 31 March unless the
     * anchor's day is reapplied on both legs.
     */
    private function retreat(Carbon $from, Carbon $anchor, string $interval, int $count): Carbon
    {
        if ($interval === 'day' || $interval === 'week') {
            $retreated = $interval === 'day'
                ? $from->copy()->subDays($count)
                : $from->copy()->subWeeks($count);

            return $retreated->setTimeFrom($anchor);
        }

        $target = $interval === 'month'
            ? $from->copy()->subMonthsNoOverflow($count)
            : $from->copy()->subYearsNoOverflow($count);

        $day = min($anchor->day, $target->daysInMonth);

        return $target->setDay($day)->setTimeFrom($anchor);
    }

    private function assertInterval(string $interval): void
    {
        if (! in_array($interval, self::INTERVALS, true)) {
            throw new InvalidArgumentException("'{$interval}' is not a billing interval.");
        }
    }

    private function assertCount(int $count): void
    {
        if ($count < 1) {
            throw new InvalidArgumentException('An interval count starts at one.');
        }
    }

    private function zone(string $timezone): DateTimeZone
    {
        // No silent fallback to UTC: a tenant with a mistyped timezone would
        // have every boundary quietly shifted, and nothing would say so.
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException("'{$timezone}' is not a timezone.");
        }

        return new DateTimeZone($timezone);
    }
}
