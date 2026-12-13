<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * The card as it now exists on the merchant's account, as the provider
 * ANSWERED the clone call (4th prohibition: never a webhook's word).
 *
 * `brand`, `lastFour` and the expiry are what a person recognises a card by
 * (2nd prohibition, owner decision 2026-10-14 D1) — read from the provider's
 * own object at the moment of cloning; no card number is, or ever was, here.
 * The clone is not attached to anything yet: until `attachMerchantPaymentMethod`
 * it is good for one use at most.
 */
final readonly class ClonedPaymentMethod
{
    public function __construct(
        public string $reference,
        public string $brand,
        public string $lastFour,
        public int $expMonth,
        public int $expYear,
        public bool $livemode,
    ) {}
}
