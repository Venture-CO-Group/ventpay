<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Contracts;

use App\Modules\Catalog\Domain\PriceNotAvailable;
use App\Modules\Catalog\Domain\ResolvedPrice;

/**
 * THE price calculator's front door (ADR 0008 4., 7.).
 *
 * The preview, the proration, the checkout and the billing run all resolve a
 * price here; a second resolution path is how a quote and an invoice start
 * disagreeing. Order:
 *
 *  1. a published price in the requested currency, and an override for the
 *     country on it — the override's amount;
 *  2. the currency's own price;
 *  3. (MNB-derived price, only with `fx_fallback_enabled` — not built; the
 *     setting does not exist, which reads as off);
 *  4. otherwise PriceNotAvailable.
 *
 * `$country` is the CONFIRMED country (Tax's `ConfirmedCustomerCountry`) the
 * running phase was pinned to, or null. Never a guess: null is "no override".
 */
interface PriceResolver
{
    /**
     * @throws PriceNotAvailable
     * @throws \InvalidArgumentException when the version is not published
     */
    public function resolve(
        string $planVersionId,
        string $currency,
        string $interval,
        int $intervalCount = 1,
        ?string $country = null,
    ): ResolvedPrice;
}
