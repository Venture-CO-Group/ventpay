<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Contracts;

use App\Modules\Catalog\Domain\PlanVersionPublished;
use App\Modules\Catalog\Domain\PriceOverrideRef;
use App\Modules\Catalog\Domain\PriceOverrideRefused;
use App\Modules\Platform\Domain\Money\Money;

/**
 * Country-level amounts on a draft version's prices (ADR 0008 3.).
 *
 * Writes exist for drafts only. The rows freeze with the version, which is what
 * lets a subscription keep resolving to the same amount for as long as it runs
 * (specifikáció 7.4, 8.2).
 */
interface PriceOverrides
{
    /**
     * Idempotent per (price, country): the same pair is the same row, and the
     * last amount stands.
     *
     * @throws PlanVersionPublished
     * @throws PriceOverrideRefused a model with no single amount, another
     *                              currency, or something that is not a country
     */
    public function set(string $priceId, string $country, Money $amount): PriceOverrideRef;

    /**
     * @throws PlanVersionPublished
     */
    public function remove(string $priceId, string $country): void;

    /**
     * @return list<PriceOverrideRef> ordered by price, then country
     */
    public function forVersion(string $planVersionId): array;
}
