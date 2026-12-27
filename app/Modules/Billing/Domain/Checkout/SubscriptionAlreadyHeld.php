<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Checkout;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A checkout for a customer who already holds a running subscription to the
 * same product.
 *
 * Changing plans is `/v1/subscriptions/{id}/change`, and replacing a card is
 * the card page; a second subscription next to the first would bill both.
 */
final class SubscriptionAlreadyHeld extends RuntimeException implements Conflict
{
    public static function by(string $customerId, string $subscriptionId): self
    {
        return new self("Customer {$customerId} already holds subscription {$subscriptionId}.");
    }

    public function problemType(): string
    {
        return 'subscription-already-held';
    }
}
