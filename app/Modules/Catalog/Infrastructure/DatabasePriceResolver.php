<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\PriceSource;
use App\Modules\Catalog\Domain\ResolvedPrice;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Tax\Domain\CountryCode;
use Illuminate\Database\DatabaseManager;

/**
 * Override, then the currency's price (ADR 0008 4.).
 *
 * The base price is read through the catalogue's own `priceFor()` — the one
 * lookup, with its published-only rule — and the override is one more indexed
 * read on top, taken only when a country is given. Every resolution costs the
 * same number of queries whatever the number of overrides.
 */
final class DatabasePriceResolver implements PriceResolver
{
    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly DatabaseManager $database,
    ) {}

    public function resolve(
        string $planVersionId,
        string $currency,
        string $interval,
        int $intervalCount = 1,
        ?string $country = null,
    ): ResolvedPrice {
        $price = $this->catalogue->priceFor($planVersionId, $currency, $interval, $intervalCount);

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
}
