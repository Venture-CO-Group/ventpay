<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

/**
 * One stored inbound event, as the processor sees it.
 *
 * The payload is on it because the dead letter and a replay need the provider's
 * own words. Nothing in the processing path reads a field out of it and treats
 * that as the current state — that is what the query-back is for.
 */
final readonly class StoredEvent
{
    public function __construct(
        public string $id,
        public string $provider,
        public string $externalEventId,
        public string $type,
        public string $payload,
        public ?string $objectReference,
        /** For finding the tenant only; see GatewayEvent::$relatedReference. */
        public ?string $relatedReference,
        public ?string $providerCreatedAt,
        public string $state,
        public int $attempts,
        public ?string $objectVersionAt,
        /** The world of the secret that verified it (ADR 0004 §7). */
        public bool $livemode = false,
    ) {}

    public function isPending(): bool
    {
        return $this->state === 'pending';
    }
}
