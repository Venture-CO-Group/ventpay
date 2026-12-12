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
        /**
         * The caller's `Idempotency-Key`, bound to the record: a retry after a
         * process died mid-call finds this record and its provider key
         * instead of opening a second one (V4b review, B1).
         */
        public ?string $requestKey = null,
    ) {}
}
