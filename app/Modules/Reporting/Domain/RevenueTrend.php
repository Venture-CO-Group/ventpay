<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use App\Modules\Platform\Domain\Money\Money;

/**
 * Booked revenue per day, forint, zero-filled — a series to draw, plus its
 * total. `points` are minor units for SCALING a line; nothing adds them up
 * but the report that made them.
 */
final readonly class RevenueTrend
{
    /**
     * @param  list<string>  $days  `Y-m-d`, ascending
     * @param  list<int>  $points  HUF minor units, same order
     */
    public function __construct(
        public array $days,
        public array $points,
        public Money $total,
        public bool $provisional,
    ) {}
}
