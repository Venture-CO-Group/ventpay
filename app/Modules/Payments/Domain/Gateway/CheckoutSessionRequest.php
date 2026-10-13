<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * A hosted page where the customer saves a card for later charges.
 *
 * Setup only: no amount, no price, no provider-side subscription. The card is
 * typed into the provider's page and never reaches us (SAQ-A); what comes
 * back is a token and a consent we record as the mandate.
 */
final readonly class CheckoutSessionRequest
{
    public function __construct(
        public string $customerReference,
        public string $successUrl,
        public string $cancelUrl,
        /** Our checkout's id, quoted back on the provider's object. */
        public string $checkoutId,
        public string $idempotencyKey,
        /** Shown above the button, and recorded as the mandate's text. */
        public string $consentText,
        /**
         * The terms the customer must accept before the button works, with a
         * link to them; null asks for no acceptance (HUMAN-QUEUE #113).
         */
        public ?string $termsText = null,
    ) {}
}
