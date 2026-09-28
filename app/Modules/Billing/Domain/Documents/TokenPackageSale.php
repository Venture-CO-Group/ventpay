<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

/**
 * A token package sale as its document records it (M6.4b): the document and
 * the snapshot of what it sold.
 */
final readonly class TokenPackageSale
{
    public function __construct(
        public DocumentRef $document,
        public string $packageId,
        public string $productKey,
        public int $tokenCount,
        public ?int $expiresAfterDays,
        /** Why the tax is waiting for a person, or null when it is decided. */
        public ?string $taxReviewReason,
    ) {}
}
