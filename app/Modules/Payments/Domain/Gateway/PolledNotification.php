<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * One notification read from a provider's feed: the event in the core's
 * words, and the raw bytes it was read as — stored like a pushed body, so a
 * replay reads what arrived.
 */
final readonly class PolledNotification
{
    public function __construct(
        public GatewayEvent $event,
        public string $payload,
    ) {}
}
