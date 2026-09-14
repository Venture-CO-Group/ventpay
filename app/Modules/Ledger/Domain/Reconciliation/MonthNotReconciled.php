<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Reconciliation;

use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The month has differences nobody has accounted for (specifikáció 14.5).
 *
 * The refusal is the feature. A close that goes through over open items is a
 * close that means nothing — the figures it freezes are the ones the
 * reconciliation said were wrong, and freezing them is what makes them
 * permanent.
 */
final class MonthNotReconciled extends RuntimeException
{
    public static function uncovered(int $year, int $month, Carbon $from, ?string $failure = null): self
    {
        return new self(
            sprintf(
                '%04d-%02d is not covered by completed reconciliation runs from %s onwards%s. Zero open '
                .'items is not the same statement as "the books agree" — a provider outage produces both.',
                $year,
                $month,
                $from->toIso8601String(),
                // Which kind of hole decides what to do about it: a run that
                // failed is re-run now, one that never happened is waited for.
                $failure === null ? ' (no run covers it)' : ' (a run failed there: '.$failure.')',
            )
        );
    }

    public static function with(int $year, int $month, int $open): self
    {
        return new self(
            sprintf(
                '%04d-%02d has %d unexplained reconciliation item(s). A month closes on figures somebody '
                .'has accounted for, not on figures nobody has looked at.',
                $year,
                $month,
                $open,
            )
        );
    }
}
