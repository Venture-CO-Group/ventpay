<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * One of the guest's own PLATFORM saved cards, as ventPay's payment-link page
 * offers it (Connect V6b, HUMAN-QUEUE #169 (b)): ventPay's id for the card, and
 * what a person recognises it by — brand, last four and, when the provider's
 * read-back gave it, the expiry (2nd prohibition, owner decision 2026-10-14
 * D1). Never a provider token or reference.
 */
final readonly class PlatformCardChoice
{
    public function __construct(
        public string $id,
        public CardBrand $brand,
        public string $lastFour,
        public ?int $expMonth,
        public ?int $expYear,
    ) {}
}
