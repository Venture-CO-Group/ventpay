<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * A guest's choice of one of their own platform cards to use at a merchant
 * (Connect V6b). `requestKey` is derived from the guest's acceptance on
 * ventPay's page (the link and the page's attempt), never random: a repeat
 * clones the SAME card on the provider and the same record here.
 */
final readonly class PlatformCardRequest
{
    public function __construct(
        public string $merchantId,
        public string $customerId,
        public string $platformPaymentMethodId,
        public string $requestKey,
    ) {}
}
