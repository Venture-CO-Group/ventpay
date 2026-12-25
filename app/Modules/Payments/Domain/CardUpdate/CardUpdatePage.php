<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\CardUpdate;

use App\Modules\Platform\Domain\Money\Money;

/**
 * What the hosted card update page shows (ADR 0007): the merchant's name,
 * the subscription's plan and — for a dunning link — the amount still owed.
 * Nothing about the card; the card is the provider's page's business.
 * `state` is `open`, `used` or `expired`.
 */
final readonly class CardUpdatePage
{
    public function __construct(
        public string $state,
        public string $merchantName,
        public string $planName,
        public ?Money $amountDue,
        public ?string $locale,
        public bool $livemode,
    ) {}
}
