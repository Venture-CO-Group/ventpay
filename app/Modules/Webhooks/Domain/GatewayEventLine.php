<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

/**
 * A stored inbound gateway event, read-only, for the tenant that owns the
 * object it is about. The payload is the REDACTED one, redacted once more on
 * the way out.
 */
final readonly class GatewayEventLine
{
    public function __construct(
        public string $id,
        public string $provider,
        public string $type,
        public ?string $objectReference,
        public string $state,
        public int $attempts,
        public bool $livemode,
        public bool $heldLive,
        public string $receivedAt,
        public string $payload,
    ) {}
}
