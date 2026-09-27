<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * When to ask again (specifikáció 15.1).
 *
 * The days are configuration. Retry timing is a commercial decision that
 * changes with what the numbers say — a payday-adjacent attempt recovers more
 * than a next-morning one — and a commercial decision belongs in a deployment,
 * not in a release.
 *
 * Two rules are in code, because they are not opinions:
 *
 * Attempts run on business days, in the TENANT's zone. A weekend retry
 * measurably recovers less, and a weekend attempt spent is a customer lost for
 * the price of nothing. The zone matters for the same reason it matters in the
 * ledger: 23:00 on Friday in Budapest is already Saturday in UTC, and the
 * attempt would slide by two days for a tenant who never left the country.
 *
 * And each attempt is strictly after the one before it. Two schedule days can
 * collapse onto the same business day once the weekend shift is applied —
 * "day 5" and "day 7" from a Monday both land on the following Monday — and
 * two attempts on one day is one attempt wasted and one customer annoyed.
 */
final class DunningSchedule
{
    /** The hour, in the tenant's zone, an attempt is made. */
    private const ATTEMPT_HOUR = 10;

    /**
     * @return Carbon|null null when the schedule has run out, which is the
     *                     signal to give up rather than to wait
     */
    public function attemptAt(int $attempt, Carbon $startedAt, string $timezone): ?Carbon
    {
        $days = $this->days();

        if ($attempt < 1 || $attempt > count($days)) {
            return null;
        }

        $local = $startedAt->copy()->setTimezone($timezone);
        // filter_var, not `=== true`: the value arrives as "1" from an .env
        // file and as a boolean from a cached config, and a weekend rule that
        // silently switches itself off for one of those is the kind of
        // difference nobody notices until the recovery numbers drop.
        $businessOnly = $this->businessOnly();

        $previous = null;

        // Every earlier attempt is recomputed rather than remembered, because
        // the shift of one attempt moves the next: the answer for attempt N
        // depends on where attempts 1..N-1 actually landed, not on where the
        // day numbers alone would put them.
        for ($index = 0; $index < $attempt; $index++) {
            $at = $local->copy()
                ->addDays($days[$index])
                ->setTime(self::ATTEMPT_HOUR, 0);

            if ($previous !== null && $at->lessThanOrEqualTo($previous)) {
                $at = $previous->copy()->addDay()->setTime(self::ATTEMPT_HOUR, 0);
            }

            if ($businessOnly) {
                while ($at->isWeekend()) {
                    $at->addDay();
                }
            }

            $previous = $at;
        }

        return $previous;
    }

    /**
     * The attempt, but never in the past. A rung counted from the start of an
     * old process — one that waited on the customer for weeks — lands before
     * today; stored as it is, the next pass charges at once, whatever the day,
     * and `business_hours_only` is walked round. Moved to the next attempt
     * slot instead: the attempt hour today if it is still ahead, otherwise
     * tomorrow, and past the weekend when the tenant only charges on
     * business days.
     */
    public function notBefore(Carbon $at, Carbon $now, string $timezone): Carbon
    {
        if ($at->greaterThan($now)) {
            return $at;
        }

        $slot = $now->copy()->setTimezone($timezone)->setTime(self::ATTEMPT_HOUR, 0);

        if ($slot->lessThanOrEqualTo($now)) {
            $slot->addDay();
        }

        if ($this->businessOnly()) {
            while ($slot->isWeekend()) {
                $slot->addDay();
            }
        }

        return $slot;
    }

    /**
     * How many attempts the schedule has — counted with the SAME filter
     * `attemptAt()` uses, so a screen cannot show a length the schedule
     * itself does not have.
     */
    public function length(): int
    {
        return count($this->days());
    }

    /**
     * A moment moved off the weekend when the tenant only charges on business
     * days — to the next business day's attempt hour. For a moment a person
     * chose; the schedule's own rungs already land on business days.
     */
    public function onBusinessDay(Carbon $at, string $timezone): Carbon
    {
        $local = $at->copy()->setTimezone($timezone);

        if (! $this->businessOnly() || ! $local->isWeekend()) {
            return $at;
        }

        while ($local->isWeekend()) {
            $local->addDay();
        }

        return $local->setTime(self::ATTEMPT_HOUR, 0);
    }

    private function businessOnly(): bool
    {
        return filter_var(Config::get('ventpay.dunning.business_hours_only', true), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return list<int>
     */
    /**
     * The attempt days, measured from the process's start (specifikáció
     * 15.1). Non-negative and strictly increasing — `0` means the day the
     * process opened, at the attempt hour, or the next slot if that hour has
     * passed (`notBefore`). Anything else is a configuration error, not a
     * schedule: a negative day lands before the failure it answers, and a
     * repeated one would ask the card twice for one rung (c-3d0 (c)).
     *
     * @return list<int>
     */
    private function days(): array
    {
        $days = array_values((array) Config::get('ventpay.dunning.schedule_days', []));

        foreach ($days as $index => $day) {
            if (! is_int($day) || $day < 0 || ($index > 0 && $day <= $days[$index - 1])) {
                throw new RuntimeException(
                    'ventpay.dunning.schedule_days must be whole, non-negative and strictly increasing days, e.g. [0, 3, 5, 7].'
                );
            }
        }

        return $days;
    }
}
