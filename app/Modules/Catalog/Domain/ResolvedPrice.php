<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

/**
 * The price a customer in a country pays for a plan version — and why.
 *
 * `price` is the catalogue's price with the override's amount already in it, so
 * every consumer — the billing run, the proration planner, the previews —
 * reads `amount` and `definition` exactly as before and needs no second code
 * path for an overridden country.
 */
final readonly class ResolvedPrice
{
    public function __construct(
        public PriceRef $price,
        public PriceSource $source,
        /** The override row that supplied the amount; null for any other source. */
        public ?string $overrideId = null,
        /** The country the override is for; null when no override applied. */
        public ?string $country = null,
        /**
         * The frozen derivation when `source` is FxDerived (the phase stores
         * it); null for every other source.
         */
        public ?FxPricePin $fxPin = null,
    ) {}
}
