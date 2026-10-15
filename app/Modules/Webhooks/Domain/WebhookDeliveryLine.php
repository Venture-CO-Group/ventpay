<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

/** One outbound delivery, as the replay list reads it. No payload, no URL. */
final readonly class WebhookDeliveryLine
{
    public function __construct(
        public string $id,
        public string $endpointId,
        public string $eventName,
        public string $eventId,
        public string $status,
        public int $attempts,
        public ?int $responseStatus,
        public ?string $failure,
        public string $at,
        public bool $replayable,
    ) {}
}
