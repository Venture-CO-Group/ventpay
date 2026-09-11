<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The subscription moved between the sweep's decision and its write.
 *
 * The sweep re-reads inside its transaction, but READ COMMITTED means a
 * cancellation committed a moment later is invisible to that read. Applying
 * the change anyway opens a phase on a dead subscription, and a phase is what
 * the billing run bills. Raised rather than ignored so the sweep's own
 * handler rolls the whole item back and leaves the schedule to the next run.
 */
final class ConcurrentScheduleApply extends RuntimeException implements Conflict
{
    public function __construct(string $subscriptionId)
    {
        parent::__construct("Subscription {$subscriptionId} changed while its scheduled change was being applied.");
    }

    public function problemType(): string
    {
        return 'concurrent-schedule-apply';
    }
}
