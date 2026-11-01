<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use Illuminate\Support\Carbon;

/**
 * A stored payment method — what the customer recognises, and nothing more.
 *
 * The brand, the last four digits and (UI v2 D1, owner decision 2026-10-14)
 * the expiry month/year are here because a person picking between two cards
 * needs to tell them apart. The number and the CVC are not, and SAQ-A holds
 * because they never reach this system. The expiry comes only from the
 * provider's queried-back object, and is never logged, audited or published.
 */
final readonly class PaymentMethodRef
{
    public function __construct(
        public string $id,
        public string $customerId,
        public string $gatewayToken,
        public ?string $brand = null,
        public ?string $lastFour = null,
        public ?Carbon $detachedAt = null,
        public ?int $expMonth = null,
        public ?int $expYear = null,
        /** The gateway that tokenised it (owner decision, 2026-11-01); null on a row from before the column was read. */
        public ?string $provider = null,
    ) {}

    public function isUsable(): bool
    {
        return $this->detachedAt === null;
    }
}
