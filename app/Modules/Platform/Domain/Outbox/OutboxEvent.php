<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Outbox;

/**
 * A domain event on its way out.
 *
 * The name is the contract other modules and the family applications listen
 * for (`subscription.created`, `payment.succeeded`), and the payload is plain
 * data: no models, no closures, nothing that cannot survive a round trip
 * through the database.
 */
final readonly class OutboxEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $name,
        public array $payload,
        public ?string $id = null,
        public ?string $tenantId = null,
    ) {}
}
