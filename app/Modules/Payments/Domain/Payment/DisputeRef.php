<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

final readonly class DisputeRef
{
    public function __construct(
        public string $id,
        public string $paymentId,
        public string $gatewayReference,
        public DisputeState $state,
        public Money $amount,
        public Carbon $openedAt,
        /**
         * Null only for a dispute opened without one — every path that
         * actually asks a provider (HUMAN-QUEUE #92 a) maps to a
         * {@see DisputeReason} and never leaves this null.
         */
        public ?DisputeReason $reason = null,
        public ?Carbon $respondBy = null,
        public ?Carbon $resolvedAt = null,
    ) {}
}
