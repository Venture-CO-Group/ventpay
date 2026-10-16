<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

/**
 * The card a payment was charged to, as a person recognises it: brand, the
 * last four digits and (UI v2 D1) the expiry the provider reported. Nothing
 * that identifies the account at the provider.
 */
final readonly class PaymentCard
{
    public function __construct(
        public ?string $brand,
        public ?string $lastFour,
        public ?int $expMonth,
        public ?int $expYear,
        /** Whether the card has been detached since (or its customer forgotten). */
        public bool $detached,
    ) {}
}
