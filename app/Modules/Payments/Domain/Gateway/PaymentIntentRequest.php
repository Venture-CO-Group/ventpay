<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

final readonly class PaymentIntentRequest
{
    public function __construct(
        public Money $amount,
        public string $customerReference,
        public string $idempotencyKey,
        public ?string $paymentMethodToken = null,
        public ?string $description = null,
    ) {}
}
