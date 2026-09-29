<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\DisputeReason;

/**
 * Stripe's dispute reason vocabulary, translated once (HUMAN-QUEUE #92 a).
 *
 * This is the only place in the codebase that knows Stripe spells it
 * `product_not_received`. An unmapped or missing reason answers `Other`,
 * never null and never a thrown exception: a dispute the provider reports
 * with a reason this table has no entry for is still a real dispute whose
 * `respond_by` clock is running, and refusing to read it would be worse than
 * reading it as "reason unknown".
 */
final class StripeDisputeReasonMapper
{
    /**
     * @var array<string, DisputeReason>
     */
    private const REASONS = [
        'fraudulent' => DisputeReason::Fraudulent,
        'duplicate' => DisputeReason::Duplicate,
        'product_not_received' => DisputeReason::ProductNotReceived,
        'product_unacceptable' => DisputeReason::ProductUnacceptable,
        'subscription_canceled' => DisputeReason::SubscriptionCanceled,
        'unrecognized' => DisputeReason::Unrecognized,
        'credit_not_processed' => DisputeReason::CreditNotProcessed,
        'customer_initiated' => DisputeReason::CustomerInitiated,
        'insufficient_funds' => DisputeReason::InsufficientFunds,
        'incorrect_account_details' => DisputeReason::IncorrectAccountDetails,
        'bank_cannot_process' => DisputeReason::BankCannotProcess,
        'debit_not_authorized' => DisputeReason::DebitNotAuthorized,
        'check_returned' => DisputeReason::CheckReturned,
        'general' => DisputeReason::General,
    ];

    public function map(?string $stripeReason): DisputeReason
    {
        if ($stripeReason === null) {
            return DisputeReason::Other;
        }

        return self::REASONS[$stripeReason] ?? DisputeReason::Other;
    }
}
