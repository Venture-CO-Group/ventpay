<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use Illuminate\Support\Carbon;

/**
 * One try at collecting a payment. No idempotency key and no provider
 * reference: internal handles, with no use on a screen.
 */
final readonly class PaymentAttempt
{
    public function __construct(
        public int $ordinal,
        public bool $offSession,
        public PaymentState $state,
        public ?string $failureCode,
        public Carbon $attemptedAt,
    ) {}
}
