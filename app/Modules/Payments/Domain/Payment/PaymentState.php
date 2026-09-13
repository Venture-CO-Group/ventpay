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
            self::RequiresAction, self::Processing => false,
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
            self::Processing, self::Succeeded, self::Failed, self::Canceled => false,
        };
    }

    /** Whether the money is ours. */
    public function isSettled(): bool
    {
        return $this === self::Succeeded;
    }
}
