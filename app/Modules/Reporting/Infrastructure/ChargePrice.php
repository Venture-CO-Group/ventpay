<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Money\Money;

/** A recurring charge's pricing model and the unit amount it was sold at (null: none known in advance). */
final readonly class ChargePrice
{
    public function __construct(
        public PricingModel $model,
        public ?Money $amount,
    ) {}
}
