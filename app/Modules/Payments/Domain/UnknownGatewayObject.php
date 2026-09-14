<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain;

use RuntimeException;

/**
 * The provider named an object we have no record of.
 *
 * Usually a race rather than a mistake: Stripe fires the webhook while the
 * transaction that recorded our side is still open, and the notification
 * arrives first. That makes this a retry, not a refusal — which is why it is
 * thrown rather than swallowed, and why the processor lets the queue back off
 * before it gives up.
 *
 * When retrying does not fix it, the event lands in the dead letter with its
 * raw body intact, and a human finds out that a reference went missing.
 */
final class UnknownGatewayObject extends RuntimeException
{
    public static function reference(string $reference): self
    {
        return new self("No ventPay record names the gateway object {$reference}.");
    }
}
