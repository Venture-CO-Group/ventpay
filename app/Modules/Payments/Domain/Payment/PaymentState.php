<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

/**
 * Where a payment is, in the core's own words (specifikáció 12.2).
 *
 * Deliberately the same shape as the gateway's intent statuses, because the
 * core has to be able to say what it saw — but it is its own enum: a provider
 * that spells a state differently, or has one more, must not change what the
 * rest of the system stores.
 */
enum PaymentState: string
{
    case RequiresPaymentMethod = 'requires_payment_method';
    case RequiresConfirmation = 'requires_confirmation';
    case RequiresAction = 'requires_action';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    /**
     * We asked, and we do not know what happened.
     *
     * A timeout or an unreadable response leaves the charge in doubt: it may
     * have gone through. Recorded as its own state rather than as a failure,
     * because a failure frees the document to be paid again — and the customer
     * is then charged twice for one invoice.
     *
     * Counts as live, so nothing else touches the document. Resolved only by
     * asking the provider what actually happened (specifikáció 12.5), which is
     * M2.3's work; until then a human can see exactly which payments are in
     * doubt by their state.
     */
    case Unknown = 'unknown';

    /**
     * Nothing more will happen on its own.
     *
     * `failed` is terminal for the *attempt*, not for the document: dunning
     * starts a new payment rather than reopening this one, so the history of
     * what was tried stays readable.
     */
    public function isFinal(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Canceled => true,
            self::RequiresPaymentMethod, self::RequiresConfirmation,
            self::RequiresAction, self::Processing, self::Unknown => false,
        };
    }

    /**
     * Whether the customer has to do something before this can move.
     *
     * `requires_action` is the SCA challenge. Specifikáció 12.3 forbids
     * retrying it silently, and the distinction the retry logic needs is
     * exactly this one.
     */
    public function needsCustomer(): bool
    {
        return match ($this) {
            self::RequiresPaymentMethod, self::RequiresConfirmation, self::RequiresAction => true,
            // Nobody is asked to do anything about an unknown outcome: asking
            // the customer to pay again is exactly the double charge.
            self::Processing, self::Succeeded, self::Failed, self::Canceled, self::Unknown => false,
        };
    }

    /** Whether the money is ours. */
    public function isSettled(): bool
    {
        return $this === self::Succeeded;
    }
}
