<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Contracts;

use App\Modules\Catalog\Domain\FxPricePin;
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
 *  3. only for a tenant with `fx_fallback_enabled` (HUMAN-QUEUE #178 (e)), and
 *     only for a fixed-amount model: the plan's price in the tenant's base
 *     currency converted by the MNB rate valid today (Budapest), rounded once to
 *     the requested currency's minor unit, source FxDerived. A derived price has
 *     no country override. No rate, or a result that rounds to nothing, is
 *     step 4;
 *  4. otherwise PriceNotAvailable.
 *
 * A derived price is PINNED by the phase that opened with it: a caller that
 * holds the phase's `FxPricePin` passes it and gets exactly that amount back,
 * whatever the rate or the switch say now.
 *
 * `$onDate` (Y-m-d) is the day a NEW derivation takes its rate from — the
 * boundary a scheduled change takes effect at, when the sweep runs late.
 * Default: today in Budapest. A pinned resolution ignores it.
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
        ?FxPricePin $pin = null,
        ?string $onDate = null,
    ): ResolvedPrice;
}
