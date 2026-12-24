<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Contracts;

use App\Modules\Subscriptions\Domain\Cancellation\CancellationStats;
use DateTimeInterface;

/**
 * The cancellation statistics Query (ADR 0009): the bound tenant and world
 * only — row level security and the mode policy decide, not a parameter.
 */
interface CancellationStatistics
{
    public function since(DateTimeInterface $from): CancellationStats;
}
