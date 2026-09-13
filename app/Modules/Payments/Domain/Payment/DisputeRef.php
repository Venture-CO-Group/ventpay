<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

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
        public ?string $reason = null,
        public ?Carbon $respondBy = null,
        public ?Carbon $resolvedAt = null,
    ) {}
}
