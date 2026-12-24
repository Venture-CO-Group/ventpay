<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/** A hosted session for a subscription that has ended or is already ending. */
final class SubscriptionNotCancellable extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('This subscription has ended or is already cancelled at its period end.');
    }

    public function problemType(): string
    {
        return 'subscription-not-cancellable';
    }
}
