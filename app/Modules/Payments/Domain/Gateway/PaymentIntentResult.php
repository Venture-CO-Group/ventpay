<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

final readonly class PaymentIntentResult
{
    public function __construct(
        public string $reference,
        public PaymentIntentStatus $status,
        public Money $amount,
        public ?string $clientSecret = null,
        /** Where the customer finishes a 3DS challenge, when one is needed. */
        public ?string $requiresActionUrl = null,
        /** The adapter's own failure code, mapped, never the provider's raw text. */
        public ?string $failureCode = null,
        /**
         * When the provider says the money moved, on its clock.
         *
         * Our own is not interchangeable with it. The reconciliation asks the
         * provider for a window and compares it against our rows dated in the
         * same one, so a payment the provider timed at 23:58 and we recorded
         * at 00:03 — a queued webhook, a replay out of the dead letter, an
         * ordinary busy minute — lands in two different windows: a missing
         * event in one and an unknown transaction in the next, for one correct
         * payment.
         *
         * Null when the provider did not say. The caller then falls back to
         * its own clock, knowingly.
         */
        public ?Carbon $settledAt = null,
        /**
         * The provider's cut on the settled charge, once known (HUMAN-QUEUE
         * #96 c). Null before settlement, and null for an adapter with no
         * `payout_reporting` — SimplePay has no balance export to read one
         * from, so it never sets this.
         */
        public ?Money $fee = null,
    ) {}
}
