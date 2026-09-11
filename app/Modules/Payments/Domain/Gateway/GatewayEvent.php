<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * A webhook, read as what it is: a notification that something may have
 * changed (specifikáció 12.5).
 *
 * Deliberately thin — an id, a type, and which object it is about. The
 * processing job asks the provider for that object's current state and
 * believes the answer, not this.
 */
final readonly class GatewayEvent
{
    public function __construct(
        public string $id,
        public string $type,
        public string $objectReference,
        public string $occurredAt,
    ) {}
}
