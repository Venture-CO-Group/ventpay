<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use Illuminate\Support\Carbon;

/**
 * One step of a process's schedule, as the system will actually treat it.
 *
 * `at` is the ACTUAL moment for a done step (the attempt row), the real
 * `next_attempt_at` for the next one, the nominal `DunningSchedule` moment for
 * a planned one — and null where nothing will happen.
 */
final readonly class PlannedAttempt
{
    public function __construct(
        public int $step,
        public ?Carbon $at,
        public ScheduleStepStatus $status,
    ) {}
}
