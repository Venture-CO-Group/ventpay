<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain;

use Illuminate\Support\Carbon;

/**
 * How much of a window a gateway account's stop history ate (HUMAN-QUEUE #95
 * b, e).
 *
 * ONE function, shared by two callers that could not otherwise be told they
 * are computing the same thing: resuming a stopped account extends the
 * first-charge window by how long it was stopped (b), and the dunning
 * entitlement ladder excludes stopped time from its day count (e). Property-
 * tested (`.claude/rules/testing.md`): intervals in any order, open
 * (unresumed) intervals, partial and fully overlapping ones.
 */
final class GatewayStopOverlap
{
    /**
     * Seconds of `[$from, $to]` that fall inside any of `$intervals`.
     *
     * Overlapping intervals are merged first, so two stop intervals that
     * cover the same stretch do not count it twice. An interval still open
     * (`resumedAt === null`) is clamped to `$to` — "stopped right now" counts
     * as stopped up to the moment being asked about, never beyond it. `$to`
     * at or before `$from` is an empty window: zero, never negative.
     *
     * @param  list<StopInterval>  $intervals
     */
    public static function stoppedSecondsBetween(Carbon $from, Carbon $to, array $intervals): int
    {
        if ($to->lessThanOrEqualTo($from)) {
            return 0;
        }

        $clamped = [];

        foreach ($intervals as $interval) {
            $start = $interval->stoppedAt->greaterThan($from) ? $interval->stoppedAt : $from;
            $end = $interval->resumedAt ?? $to;
            $end = $end->lessThan($to) ? $end : $to;

            if ($end->lessThanOrEqualTo($start)) {
                continue;
            }

            $clamped[] = [$start, $end];
        }

        if ($clamped === []) {
            return 0;
        }

        usort($clamped, fn (array $a, array $b): int => $a[0]->timestamp <=> $b[0]->timestamp);

        $total = 0;
        [$mergedStart, $mergedEnd] = $clamped[0];

        for ($i = 1; $i < count($clamped); $i++) {
            [$start, $end] = $clamped[$i];

            if ($start->lessThanOrEqualTo($mergedEnd)) {
                // Overlapping or touching: one stretch, not two.
                if ($end->greaterThan($mergedEnd)) {
                    $mergedEnd = $end;
                }

                continue;
            }

            $total += (int) $mergedEnd->diffInSeconds($mergedStart, true);
            $mergedStart = $start;
            $mergedEnd = $end;
        }

        $total += (int) $mergedEnd->diffInSeconds($mergedStart, true);

        return $total;
    }
}
