<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A hosted checkout on a MERCHANT'S provider account (ADR 0012 2., 7.): a
 * direct charge — the merchant is the seller, the money lands on their
 * account, and the platform only ever asks for its fee (`platformFee`; zero
 * is not sent at all).
 *
 * `paymentId` is ventPay's own label for whoever reads the provider's
 * dashboard; an incoming event is NEVER resolved through it (ADR 0012 14., B1).
 *
 * `mandateText` is shown to the guest on the hosted page when the card is
 * saved for later (12.3): present exactly when `saveCard` is.
 */
final readonly class MerchantCheckoutRequest
{
    public function __construct(
        public string $accountReference,
        public string $paymentId,
        public Money $amount,
        public Money $platformFee,
        public string $description,
        public string $successUrl,
        public string $cancelUrl,
        public bool $saveCard,
        public ?string $mandateText,
        public ?string $customerReference,
        public string $idempotencyKey,
        /**
         * V4c (ADR 0012 7.): the guest accepted the mandate on ventPay's own
         * page (`/m/pay`), so the hosted page saves the card without showing
         * the text again — `saveCard` with no `mandateText`.
         */
        public bool $consentOnVentPayPage = false,
    ) {}
}
