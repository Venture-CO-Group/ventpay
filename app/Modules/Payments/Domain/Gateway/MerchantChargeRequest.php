<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

/**
 * An off-session charge on a MERCHANT'S account (ADR 0012 2., Connect V4b): a
 * direct charge to the guest's card saved there, merchant-initiated under the
 * guest's mandate (12.3). One call — confirmed at creation — so one
 * idempotency key covers it (`merchant-payment:<id>:charge`, ADR 0012 12.).
 *
 * `paymentId` is a label for the merchant's dashboard; an event is never
 * resolved through it (ADR 0012 14., B1). A zero `platformFee` is not sent.
 */
final readonly class MerchantChargeRequest
{
    public function __construct(
        public string $accountReference,
        public string $paymentId,
        public Money $amount,
        public Money $platformFee,
        public string $customerReference,
        public string $paymentMethodReference,
        public string $idempotencyKey,
        /**
         * V6b: the guest is on ventPay's page, paying with a card ventPay just
         * cloned and attached for them — a customer-present charge that also
         * sets the card up for the mandate's later off-session charges. Never
         * the default: every other charge is merchant-initiated.
         */
        public bool $guestPresent = false,
        /**
         * V6b: where the provider's own challenge page (3-D Secure) sends the guest back
         * — ventPay's own page, never the merchant's. Only for a guest-present charge.
         */
        public ?string $returnUrl = null,
    ) {}
}
