<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

use DateTimeImmutable;

/** A configured save offer (ADR 0009): a coupon, for one plan or every plan. */
final readonly class SaveOfferView
{
    public function __construct(
        public string $id,
        public string $couponId,
        public ?string $planId,
        public bool $active,
        public DateTimeImmutable $createdAt,
    ) {}
}
