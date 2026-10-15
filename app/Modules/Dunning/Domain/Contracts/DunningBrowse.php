<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain\Contracts;

use App\Modules\Dunning\Domain\DunningAttempt;
use App\Modules\Dunning\Domain\DunningPage;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Dunning\Domain\DunningState;
use App\Modules\Dunning\Domain\PlannedAttempt;
use App\Modules\Platform\Domain\Listing\ListFilter;

/**
 * Dunning for people who look at it — the admin list, the detail, and the
 * money rail's step.
 *
 * READ ONLY. Overriding a process (stopping it, retrying now) is a write with
 * money on it, the admin surface's first; it gets its own packet.
 */
interface DunningBrowse
{
    public function page(?string $cursor = null, int $limit = 25, ?DunningState $state = null, ListFilter $filter = new ListFilter): DunningPage;

    /** Null for anything that is not this tenant's process, a non-id included. */
    public function detail(string $processId): ?DunningProcess;

    /** @return list<DunningAttempt> */
    public function attempts(string $processId): array;

    /**
     * The schedule as the system will actually treat it: done steps at their
     * actual moment, the next at the real `next_attempt_at`, later ones at the
     * nominal `DunningSchedule` moment — and, for a process waiting on the
     * customer or already ended, no moment at all (`ScheduleStepStatus`).
     *
     * @return list<PlannedAttempt>
     */
    public function schedule(DunningProcess $process): array;

    /**
     * How many attempts the schedule has, never fewer than the process has
     * already made.
     */
    public function plannedAttempts(?DunningProcess $process = null): int;

    /**
     * For each subscription with an OPEN process, how many times the provider
     * has answered — the money rail's pulse step (specifikáció 20.2). Closed
     * processes are absent: a rail must not pulse for a dunning that is over.
     *
     * @param  list<string>  $subscriptionIds
     * @return array<string, int>
     */
    public function openStepsFor(array $subscriptionIds): array;
}
