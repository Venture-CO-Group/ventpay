<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use Illuminate\Support\Carbon;

/**
 * A stored payment method — what the customer recognises, and nothing more.
 *
 * The brand and the last four digits are here because a person picking
 * between two cards needs to tell them apart. The number, the CVC and the
 * expiry are not, and never were: SAQ-A holds only because they never reach
 * this system.
 */
final readonly class PaymentMethodRef
{
    public function __construct(
        public string $id,
        public string $customerId,
        public string $gatewayToken,
        public ?string $brand = null,
        public ?string $lastFour = null,
        public ?int $expiresMonth = null,
        public ?int $expiresYear = null,
        public ?Carbon $detachedAt = null,
    ) {}

    public function isUsable(): bool
    {
        return $this->detachedAt === null;
    }
}
