<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\FxPricePin;
use App\Modules\Catalog\Domain\PriceNotAvailable;
use App\Modules\Catalog\Domain\PriceSource;
use App\Modules\Catalog\Domain\ResolvedPrice;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantSettings;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use App\Modules\Tax\Domain\CountryCode;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Override, then the currency's price, then — for a tenant that switched it
 * on — the MNB-derived price (ADR 0008 4., HUMAN-QUEUE #178 (e)).
 *
 * The base price is read through the catalogue's own `priceFor()` — the one
 * lookup, with its published-only rule — and the override is one more indexed
 * read on top, taken only when a country is given. Every resolution costs the
 * same number of queries whatever the number of overrides. The derivation is
 * paid for only by a resolution that would otherwise have failed.
 */
final class DatabasePriceResolver implements PriceResolver
{
    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly DatabaseManager $database,
        private readonly TenantSettings $settings,
        private readonly Fx $fx,
        private readonly Currencies $currencies,
    ) {}

    public function resolve(
        string $planVersionId,
        string $currency,
        string $interval,
        int $intervalCount = 1,
        ?string $country = null,
        ?FxPricePin $pin = null,
        ?string $onDate = null,
    ): ResolvedPrice {
        if ($pin !== null) {
            // The phase was sold at this amount; nothing is asked again.
            return $this->pinned($planVersionId, $currency, $interval, $intervalCount, $pin);
        }

        try {
            $price = $this->catalogue->priceFor($planVersionId, $currency, $interval, $intervalCount);
        } catch (PriceNotAvailable $notAvailable) {
            return $this->derived($planVersionId, $currency, $interval, $intervalCount, $notAvailable, $onDate);
        }

        if ($country === null || ! $price->definition->model->isOverridable()) {
            return new ResolvedPrice($price, PriceSource::Currency);
        }

        $override = $this->database->connection()->table('price_country_overrides')
            ->where('price_id', $price->id)
            ->where('country', CountryCode::parse($country)->value)
            ->first(['id', 'country', 'amount_minor']);

        if ($override === null) {
            return new ResolvedPrice($price, PriceSource::Currency);
        }

        return new ResolvedPrice(
            price: $price->withAmount(Money::of((int) $override->amount_minor, $price->definition->currency)),
            source: PriceSource::Override,
            overrideId: (string) $override->id,
            country: (string) $override->country,
        );
    }

    /**
     * The third step. Every way out that is not a derived price rethrows the
     * original refusal: the caller asked for a currency, and "no price in it"
     * is the answer whatever stopped the derivation.
     */
    private function derived(string $planVersionId, string $currency, string $interval, int $intervalCount, PriceNotAvailable $refusal, ?string $onDate): ResolvedPrice
    {
        $base = $this->settings->baseCurrency();

        if ($currency === $base || ! $this->settings->fxFallbackEnabled()) {
            throw $refusal;
        }

        try {
            $basePrice = $this->catalogue->priceFor($planVersionId, $base, $interval, $intervalCount);
        } catch (PriceNotAvailable) {
            throw $refusal;
        }

        // Fixed-unit models only, as the overrides: a tier table or a usage
        // price has no single amount to convert.
        if (! $basePrice->definition->model->isOverridable() || $basePrice->amount === null) {
            throw $refusal;
        }

        try {
            $target = $this->currencies->get($currency);

            // The rate valid today in Budapest, as the Fx module defines "valid":
            // that day's quotation or the newest before it, refused past the
            // staleness threshold. One expression, one rounding, half up.
            $conversion = $this->fx->convert($basePrice->amount, $target, $onDate ?? Date::now('Europe/Budapest')->toDateString());
        } catch (FxRateTooOld|UnknownCurrency) {
            throw $refusal;
        }

        $quoteDate = $conversion->quoteDate();

        // Nothing sells for nothing: a price that rounds to zero minor units is
        // a currency the base price is too small to be expressed in.
        if ($conversion->amount->amountMinor <= 0 || $quoteDate === null) {
            throw $refusal;
        }

        return new ResolvedPrice(
            price: $basePrice->inCurrency($conversion->amount),
            source: PriceSource::FxDerived,
            fxPin: new FxPricePin($conversion->amount->amountMinor, $conversion->rateIds(), $quoteDate, $currency, $base),
        );
    }

    private function pinned(string $planVersionId, string $currency, string $interval, int $intervalCount, FxPricePin $pin): ResolvedPrice
    {
        // The pin names what it was sold in and converted from: a pin is not a
        // licence to price another currency, and the base is the phase's own,
        // not whatever the tenant's setting says today.
        if ($pin->currency !== $currency) {
            throw new InvalidArgumentException("A price pinned in {$pin->currency} cannot price {$currency}.");
        }

        $basePrice = $this->catalogue->priceFor($planVersionId, $pin->baseCurrency, $interval, $intervalCount);

        return new ResolvedPrice(
            price: $basePrice->inCurrency(Money::of($pin->amountMinor, $this->currencies->get($currency))),
            source: PriceSource::FxDerived,
            fxPin: $pin,
        );
    }
}
