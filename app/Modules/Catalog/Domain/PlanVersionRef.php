<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

/**
 * A plan version as the rest of the system refers to it.
 *
 * A subscription stores this id and keeps it: that reference is the whole of
 * grandfathering, because the rows behind it cannot change.
 */
final readonly class PlanVersionRef
{
    public function __construct(
        public string $id,
        public string $planId,
        public int $version,
        public ?string $publishedAt = null,
    ) {}

    public function isPublished(): bool
    {
        return $this->publishedAt !== null;
    }
}
