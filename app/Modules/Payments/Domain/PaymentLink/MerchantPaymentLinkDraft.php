<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/**
 * What a payment link asks the guest for (V4c). The mandate, if any, is an
 * offer the GUEST accepts on `/m/pay` — never the staff member who made the
 * link. `requestKey` is the caller's Idempotency-Key, hashed with the caller.
 */
final readonly class MerchantPaymentLinkDraft
{
    public function __construct(
        public string $merchantId,
        public string $customerId,
        public MerchantPaymentPurpose $purpose,
        public Money $amount,
        public ?string $description,
        public ?string $externalRef,
        public ?MandateOffer $mandateOffer,
        public DateTimeImmutable $expiresAt,
        public ?string $requestKey,
        /**
         * What the request asked for, hashed (review SHOULD 4): the same key
         * with another body is a reused key, not a retry.
         */
        public ?string $requestHash = null,
        /**
         * V6b (HUMAN-QUEUE #169 (b)): the page offers the guest's own platform
         * saved cards beside the hosted page. Needs the mandate offer: a card
         * is never cloned onto a merchant without the guest's consent to it.
         */
        public bool $offerSavedCards = false,
    ) {}
}
