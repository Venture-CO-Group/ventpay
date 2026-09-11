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

    public function days(): int
    {
        return (int) $this->start->diffInDays($this->end);
    }
}
