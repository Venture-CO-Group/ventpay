<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

use RuntimeException;

/**
 * The event names an object no tenant claims.
 *
 * Webhooks' own, not Payments': the question here is whose the reference is,
 * and the module that cannot answer it is this one. Payments has an exception
 * of its own for the different question — "you told me whose it is, and I have
 * no such record."
 *
 * Usually a race rather than a mistake: the provider fires the notification
 * while the transaction that recorded the reference is still open, and it
 * arrives first. That makes this a retry, not a refusal — thrown so the queue
 * backs off before it gives up, and so that giving up leaves a dead letter
 * somebody reads.
 */
final class UnresolvedGatewayObject extends RuntimeException
{
    public static function reference(string $provider, string $reference): self
    {
        return new self("No tenant claims the {$provider} object {$reference}.");
    }
}
