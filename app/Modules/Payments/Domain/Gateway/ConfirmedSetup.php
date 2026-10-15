<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * What the provider says a card-saving operation produced.
 *
 * The provider's answer to our question, never a webhook's word for it. A
 * card counts as saved only when `succeeded` is true AND it was saved for
 * off-session use — a card stored for one on-session payment carries no
 * consent to the renewals this system makes.
 */
final readonly class ConfirmedSetup
{
    public function __construct(
        public string $reference,
        public bool $succeeded,
        public bool $offSession,
        public ?string $customerReference,
        public ?string $paymentMethodToken,
        /** What a customer recognises their card by, and nothing more. */
        public ?string $brand,
        public ?string $lastFour,
        /** The provider's own mandate, where the payment method has one. */
        public ?string $mandateReference,
        /**
         * Where the card was issued, ISO 3166 alpha-2 (#107 (a)) — tax
         * evidence, not card data.
         */
        public ?string $country = null,
        /**
         * The card's expiry (UI v2 D1), read from the provider's queried-back
         * object only — never from a webhook, never logged or audited.
         */
        public ?int $expMonth = null,
        public ?int $expYear = null,
    ) {}

    public function usable(): bool
    {
        return $this->succeeded && $this->offSession && $this->paymentMethodToken !== null;
    }
}
