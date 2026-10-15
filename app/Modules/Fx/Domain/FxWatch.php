<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use Illuminate\Support\Carbon;

/**
 * The latest quotation of one currency next to the one before it.
 *
 * Decimal arithmetic on strings (bcmath): a rate is a multiplier, never a
 * float. Moves are per unit, so a quotation per 100 and one per 1 compare.
 */
final readonly class FxWatch
{
    public function __construct(
        public string $currency,
        public string $quoteDate,
        public string $rate,
        public int $unit,
        public ?string $previousRate = null,
        public ?int $previousUnit = null,
    ) {}

    public function ageDays(string $onDate): int
    {
        return max(0, (int) Carbon::parse($this->quoteDate)->diffInDays(Carbon::parse($onDate)));
    }

    /**
     * Older than the configured number of days — the same cut-off
     * `RateTableFx` refuses to convert past.
     */
    public function isStale(string $onDate, int $maxStaleDays): bool
    {
        return $this->ageDays($onDate) > $maxStaleDays;
    }

    /**
     * Signed move against the previous quotation, in percent with one
     * decimal ("+1.8", "-0.4"); null when there is nothing to compare to.
     */
    public function movePercent(): ?string
    {
        $change = $this->change();

        if ($change === null) {
            return null;
        }

        $rounded = bcadd($change, bccomp($change, '0', 12) < 0 ? '-0.05' : '0.05', 1);

        if (bccomp($rounded, '0', 1) === 0) {
            return '0.0';
        }

        return (bccomp($rounded, '0', 1) > 0 ? '+' : '').$rounded;
    }

    /**
     * Whether the move is strictly larger than `$limitBasisPoints` (one basis
     * point is a hundredth of a percent), in either direction. Compared at
     * full precision, not on the rounded display, and in integers on the
     * limit's side: a threshold of 1.5% is 150, never a float.
     */
    public function movesBeyondBasisPoints(int $limitBasisPoints): bool
    {
        $change = $this->change();

        return $change !== null && bccomp(bcmul(ltrim($change, '-'), '100', 12), (string) $limitBasisPoints, 12) > 0;
    }

    private function change(): ?string
    {
        if ($this->previousRate === null || $this->previousUnit === null || $this->previousUnit < 1 || $this->unit < 1) {
            return null;
        }

        $before = bcdiv($this->previousRate, (string) $this->previousUnit, 12);
        $now = bcdiv($this->rate, (string) $this->unit, 12);

        if (bccomp($before, '0', 12) <= 0) {
            return null;
        }

        return bcdiv(bcmul(bcsub($now, $before, 12), '100', 12), $before, 12);
    }
}
