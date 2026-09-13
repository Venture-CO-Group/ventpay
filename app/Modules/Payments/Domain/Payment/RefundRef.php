<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

final readonly class RefundRef
{
    public function __construct(
        public string $id,
        public string $paymentId,
        public Money $amount,
        public PaymentState $state,
        public string $reasonCode,
        public ?string $gatewayReference = null,
        public ?string $failureCode = null,
        public ?Carbon $refundedAt = null,
    ) {}
}
