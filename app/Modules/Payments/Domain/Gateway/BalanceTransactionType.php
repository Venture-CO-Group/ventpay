<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * What kind of movement the provider is reporting.
 *
 * A closed list in the core's own words, mapped by the adapter — the provider
 * has dozens of types and they change; what the reconciliation can act on is
 * these.
 */
enum BalanceTransactionType: string
{
    case Charge = 'charge';
    case Refund = 'refund';
    case Dispute = 'dispute';
    case DisputeReversal = 'dispute_reversal';
    /** A refund that went out and came back (HUMAN-QUEUE #37). */
    case RefundReversal = 'refund_reversal';
    case Payout = 'payout';
    /** Anything the adapter knows about but the reconciliation does not act on. */
    case Other = 'other';

    /**
     * Whether this movement should have a record of ours behind it.
     *
     * A payout is money moving from the provider's balance to our bank and has
     * no payment behind it; an adjustment is the provider's own correction.
     * Looking for our record of either would report every payout as a missing
     * event, which is how a reconciliation teaches people to ignore it.
     */
    public function expectsOurRecord(): bool
    {
        return match ($this) {
            self::Charge, self::Refund, self::Dispute, self::DisputeReversal, self::RefundReversal => true,
            self::Payout, self::Other => false,
        };
    }
}
