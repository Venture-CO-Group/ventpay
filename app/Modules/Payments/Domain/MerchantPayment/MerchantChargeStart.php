<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Money;

/**
 * An off-session charge to a guest's card saved at a merchant (Connect V4b,
 * ADR 0012 2., 14. (a)). The return addresses are for the guest the issuer
 * may still want: they come back through a new hosted page on the merchant's
 * account (ADR 0012 2.: "a visszahozott vendég új, on-session Checkouton
 * fizet").
 */
final readonly class MerchantChargeStart
{
    public function __construct(
        public string $merchantId,
        public string $customerId,
        public string $paymentMethodId,
        public MerchantPaymentPurpose $purpose,
        public Money $amount,
        public string $description,
        public string $successUrl,
        public string $cancelUrl,
        public ?string $externalRef,
    ) {}
}
