<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

final readonly class RefundResult
{
    public function __construct(
        public string $reference,
        public Money $amount,
        public PaymentIntentStatus $status,
    ) {}
}
