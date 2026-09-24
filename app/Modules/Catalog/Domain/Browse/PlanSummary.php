<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

/**
 * One plan as the catalogue screen lists it.
 */
final readonly class PlanSummary
{
    public function __construct(
        public string $id,
        public string $productKey,
        public string $productName,
        public string $planKey,
        public string $name,
        public bool $active,
        /** The last PUBLISHED version — what a new subscription is sold on. Null: none yet. */
        public ?int $currentVersion,
        /** The newest version still a draft, if any. */
        public ?int $draftVersion,
    ) {}
}
