<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\CardUpdate;

use DateTimeImmutable;

/**
 * A card update link as the API shows it (M7.6, ADR 0007): never its token,
 * never a provider field. `status` is `active`, `used`, `expired` or `revoked`.
 */
final readonly class CardUpdateLinkView
{
    public function __construct(
        public string $id,
        public string $subscriptionId,
        public string $customerId,
        public CardUpdateOrigin $origin,
        public string $status,
        public DateTimeImmutable $expiresAt,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $usedAt,
    ) {}
}
