<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

/**
 * The subscription base at one moment, plus movement over a window.
 *
 * Churn is given as its two parts rather than as a ratio. A ratio hides which
 * number moved — a churn rate that doubles because the denominator fell is a
 * different business event from one that doubles because customers left — and
 * the reader can divide.
 */
final readonly class SubscriptionsSnapshot
{
    /**
     * @param  array<string, int>  $countsByState
     */
    public function __construct(
        public string $asOf,
        public string $windowStart,
        public string $windowEnd,
        public array $countsByState,
        public int $started,
        public int $ended,
        public int $activeAtWindowStart,
        public bool $provisional,
    ) {}
}
