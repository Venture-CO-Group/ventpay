<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

use DateTimeImmutable;

/**
 * A document link as the API shows it (M7.7, ADR 0007): never its token.
 * `status` is `active`, `expired` or `revoked`.
 */
final readonly class DocumentLinkView
{
    public function __construct(
        public string $id,
        public string $billingDocumentId,
        public string $customerId,
        public DocumentLinkOrigin $origin,
        public string $status,
        public DateTimeImmutable $expiresAt,
        public DateTimeImmutable $createdAt,
    ) {}
}
