<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

final readonly class FeatureLimit
{
    public function __construct(
        public string $key,
        /** Null is unlimited, not zero: a quota of zero forbids the feature. */
        public ?int $limit,
    ) {}
}
