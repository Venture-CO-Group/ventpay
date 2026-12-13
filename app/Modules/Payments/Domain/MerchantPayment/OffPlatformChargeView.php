<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/**
 * A charge on a ventPay-cloned card that ventPay did not make (Connect V6b).
 * ventPay ids and what a person recognises the card by — no provider
 * reference.
 */
final readonly class OffPlatformChargeView
{
    public function __construct(
        public string $id,
        public string $merchantId,
        public string $merchantPaymentMethodId,
        public Money $amount,
        public MerchantIntentState $state,
        public CardBrand $cardBrand,
        public string $cardLast4,
        public DateTimeImmutable $detectedAt,
    ) {}
}
