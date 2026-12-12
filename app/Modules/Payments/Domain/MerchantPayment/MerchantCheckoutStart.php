<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/**
 * An on-session guest payment to a merchant, through the provider's hosted
 * page (ADR 0012 7.). The platform fee is not here: it comes from the
 * tenant's settings, never from the caller (ADR 0012 2.).
 */
final readonly class MerchantCheckoutStart
{
    public function __construct(
        public string $merchantId,
        public string $customerId,
        public MerchantPaymentPurpose $purpose,
        public Money $amount,
        public string $description,
        public string $successUrl,
        public string $cancelUrl,
        public ?string $externalRef,
        public ?MandateOffer $mandateOffer,
        /** V4c: an opening of this payment link (`/m/pay`). */
        public ?string $paymentLinkId = null,
        /**
         * V4c (ADR 0012 7.): the guest accepted `mandateOffer` on ventPay's
         * own page at this moment; the hosted page does not repeat the text.
         */
        public ?DateTimeImmutable $mandateAcceptedAt = null,
        /**
         * Review B1: what the hosted page shows beside its button in place of
         * a text too long for it — a versioned sentence naming the merchant.
         * Null: the offer's own text.
         */
        public ?string $mandateCheckoutText = null,
        /** When the hosted page stops taking payment; null: the provider's default. */
        public ?DateTimeImmutable $expiresAt = null,
    ) {}
}
