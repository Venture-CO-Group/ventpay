<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * What cloning a guest's platform card onto a merchant's account produced, on
 * the provider's side only (Connect V6b): nothing of it is a mandate yet, and
 * nothing is chargeable. `existingMethodId` names a clone of THIS card that is
 * already attached at this merchant — reused, not cloned twice.
 *
 * The provider's references travel inside the module only; `brand`,
 * `lastFour` and the expiry are the provider's answer to the clone call.
 */
final readonly class PlatformCardClone
{
    public function __construct(
        public string $merchantId,
        public string $customerId,
        public string $platformPaymentMethodId,
        public string $providerReference,
        public string $merchantCustomerReference,
        public string $brand,
        public string $lastFour,
        public int $expMonth,
        public int $expYear,
        public ?string $existingMethodId,
    ) {}
}
