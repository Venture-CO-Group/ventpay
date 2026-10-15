<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use Illuminate\Support\Carbon;

/**
 * A payment method, reduced to what a person may see (`PaymentMethodDirectory`).
 */
final readonly class PaymentMethodSummary
{
    public function __construct(
        public ?string $brand,
        public ?string $lastFour,
        public ?Carbon $detachedAt,
        public ?int $expMonth = null,
        public ?int $expYear = null,
    ) {}
}
