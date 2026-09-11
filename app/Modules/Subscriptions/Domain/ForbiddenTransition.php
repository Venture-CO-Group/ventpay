<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The lifecycle does not allow that move.
 *
 * A conflict rather than a bad request: nothing about the call was malformed,
 * the subscription is simply not in a state where it makes sense — and
 * retrying will not change that.
 */
final class ForbiddenTransition extends RuntimeException implements Conflict
{
    public static function between(SubscriptionState $from, SubscriptionState $to): self
    {
        return new self("A subscription cannot go from {$from->value} to {$to->value}.");
    }

    public function problemType(): string
    {
        return 'forbidden-transition';
    }
}
