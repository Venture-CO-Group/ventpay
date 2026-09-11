<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The subscription moved between the decision and the write.
 *
 * The state machine answers about the state that was read; if something else
 * changed it in between, that answer is about a subscription that no longer
 * exists in that form. A webhook writing past_due over a cancellation would
 * leave a terminal subscription entitled again — and the event row it wrote
 * would make the history look consistent.
 */
final class ConcurrentStateChange extends RuntimeException implements Conflict
{
    public function __construct(string $subscriptionId, SubscriptionState $expected)
    {
        parent::__construct(
            "Subscription {$subscriptionId} is no longer {$expected->value}; the change was decided on stale state."
        );
    }

    public function problemType(): string
    {
        return 'concurrent-state-change';
    }
}
