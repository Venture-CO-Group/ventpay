<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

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
        /**
         * When the provider says the money went back, on its clock.
         *
         * The last of the four moments the reconciliation windows on — a
         * payment's settlement, a dispute's opening and resolution, and this.
         * The refund path is the one that is live today: a `refund.updated`
         * webhook is queued, retried and sometimes replayed out of a dead
         * letter days later, so a refund the provider timed at 23:58 and we
         * wrote down on the fifth of the next month is a missing event in one
         * month and an unknown transaction in the next.
         *
         * Null when the provider did not say — on the create path it never
         * does, and there our clock is within one round trip of the truth.
         */
        public ?Carbon $settledAt = null,
        /**
         * When the provider booked the money BACK after it had gone out
         * (HUMAN-QUEUE #37) — the refund failed after its own movement. Null
         * when it did not, or when the provider did not say.
         */
        public ?Carbon $reversedAt = null,
    ) {}
}
