<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

/** One month (UTC, `YYYY-MM`) of one plan. */
final readonly class CancellationStatsRow
{
    public function __construct(
        public string $month,
        public string $planId,
        public int $cancelled,
        public int $offered,
        public int $accepted,
        public int $abandoned,
    ) {}
}
