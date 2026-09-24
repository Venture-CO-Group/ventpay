<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

final readonly class PlanSummaryPage
{
    /**
     * @param  list<PlanSummary>  $plans
     */
    public function __construct(
        public array $plans,
        public ?string $nextCursor = null,
    ) {}
}
