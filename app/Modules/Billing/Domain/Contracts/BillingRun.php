<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use Illuminate\Support\Carbon;

/**
 * The scheduled billing run (specifikáció 10.1).
 *
 * Every step is idempotent and resumable, which is not a nicety: the job is
 * killed by deploys, by workers running out of memory, and by the operator
 * who restarts it at noon because the morning's run looked wrong. Restarting
 * it must never invoice anybody twice, and must never leave a period
 * uninvoiced because a process died between choosing the work and doing it.
 */
interface BillingRun
{
    /**
     * Runs the billing for everything due at this moment, and returns how many
     * documents it raised.
     *
     * The moment is a parameter rather than the clock so that a run can be
     * repeated for an hour that has passed — which is what resuming is.
     */
    public function execute(Carbon $scheduledFor): int;
}
