<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

/**
 * What the guest posted on `/m/pay/{token}` to pay with a saved platform card
 * (Connect V6b): the card ventPay's page offered, the consent to the link's
 * merchant-addressed mandate, the digest of the text they were shown (the echo
 * the mandate is recorded on), and the page's attempt — one per page render, so
 * a double submit is one payment.
 */
final readonly class MerchantPaymentLinkCardChoice
{
    public function __construct(
        public string $cardId,
        public bool $acceptMandate,
        public string $mandateDigest,
        public string $attempt,
    ) {}
}
