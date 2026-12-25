<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Money\Money;

final readonly class PriceView
{
    /**
     * @param  list<TierView>  $tiers  empty unless the model is tiered
     */
    public function __construct(
        public string $currency,
        public string $interval,
        public int $intervalCount,
        public PricingModel $model,
        /** Null for tiered prices: the amounts live on the tiers. */
        public ?Money $amount,
        public ?int $packageSize,
        public ?string $meterKey,
        public array $tiers,
        /** The price row's id, for a screen that addresses it (a country override). */
        public ?string $id = null,
        /** `exclusive` or `inclusive` (M7.4). */
        public string $taxBehavior = 'exclusive',
    ) {}
}
