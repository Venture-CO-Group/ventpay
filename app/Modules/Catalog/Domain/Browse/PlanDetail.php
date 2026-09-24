<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

final readonly class PlanDetail
{
    /**
     * @param  list<PlanVersionView>  $versions  newest first
     */
    public function __construct(
        public PlanSummary $plan,
        public array $versions,
    ) {}
}
