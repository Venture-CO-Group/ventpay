<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Money\Money;

/**
 * Money that has left a payment, or may have — split the way a finance
 * reader needs it.
 *
 *   refunded         succeeded refunds: money that went back
 *   refundsInFlight  processing, awaiting action, or unknown — an unknown
 *                    refund may well have gone out
 *   withheld         disputes the acquirer is holding money for
 *                    (`DisputeState::isWithheld()`), lost ones included
 *
 * ONE RULE FOR THE SCREEN AND THE WRITE SIDE. The first payments screen
 * showed "refunded" alone, so a 10 000 HUF payment with a 4 000 unknown
 * refund and a 6 000 lost dispute read as healthy with nothing refunded —
 * while `DatabasePayments::committedOutflow()` already counted all 10 000 as
 * committed. The state lists live here now, and both read them.
 */
final readonly class PaymentOutflow
{
    public function __construct(
        public Money $refunded,
        public Money $refundsInFlight,
        public Money $withheld,
    ) {}

    /**
     * Refund states whose money is out, or may be.
     *
     * @return list<PaymentState>
     */
    public static function inFlightRefundStates(): array
    {
        return [PaymentState::Processing, PaymentState::RequiresAction, PaymentState::Unknown];
    }

    /**
     * Dispute states whose money the acquirer holds.
     *
     * @return list<DisputeState>
     */
    public static function withheldDisputeStates(): array
    {
        return array_values(array_filter(DisputeState::cases(), fn (DisputeState $s): bool => $s->isWithheld()));
    }

    /** Something a person should look at: money in motion or held. */
    public function needsAttention(): bool
    {
        return ! $this->refundsInFlight->isZero() || ! $this->withheld->isZero();
    }
}
