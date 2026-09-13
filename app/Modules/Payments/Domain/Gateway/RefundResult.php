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
        /**
         * The adapter's own failure code, mapped, when the refund did not
         * happen.
         *
         * Without it a throttled request and a charge that was already
         * refunded are both just "failed": the first is never retried and the
         * second, retried with a fresh key, refunds twice.
         */
        public ?string $failureCode = null,
    ) {}
}
