<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Contracts;

use App\Modules\Catalog\Domain\Browse\CouponPage;
use App\Modules\Catalog\Domain\Browse\PlanDetail;
use App\Modules\Catalog\Domain\Browse\PlanSummaryPage;

/**
 * The catalogue for the admin screen. Read only — writes go through
 * `Catalogue` and `Coupons`, and the admin's own writes come in a packet of
 * their own, sized for audit and idempotency.
 */
interface CatalogueBrowse
{
    public function plans(?string $cursor = null, int $limit = 25): PlanSummaryPage;

    /** Null for anything that is not this tenant's plan, a non-id included. */
    public function plan(string $planId): ?PlanDetail;

    public function coupons(?string $cursor = null, int $limit = 25): CouponPage;
}
