<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use Illuminate\Support\Carbon;

/**
 * One step of a process's schedule, as `DunningSchedule` computes it — the
 * same computation that decides when the customer is actually charged, so the
 * screen cannot show a plan the system is not following.
 */
final readonly class PlannedAttempt
{
    public function __construct(
        public int $attempt,
        public Carbon $at,
        public bool $done,
    ) {}
}
