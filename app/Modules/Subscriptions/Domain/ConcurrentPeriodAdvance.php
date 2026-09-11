<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Somebody else moved this subscription's period first.
 *
 * Raised rather than ignored: two billing runs that both advance the same
 * subscription skip a period, and the skipped one is never invoiced. The
 * caller's right answer is to re-read and decide again, which is why this is a
 * conflict and not a failure.
 */
final class ConcurrentPeriodAdvance extends RuntimeException implements Conflict
{
    public function __construct(string $subscriptionId)
    {
        parent::__construct("Subscription {$subscriptionId} has already moved to another period.");
    }

    public function problemType(): string
    {
        return 'concurrent-period-advance';
    }
}
