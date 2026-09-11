<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

final readonly class RefundRequest
{
    public function __construct(
        public string $paymentReference,
        public Money $amount,
        public string $idempotencyKey,
        public ?string $reason = null,
    ) {}
}
