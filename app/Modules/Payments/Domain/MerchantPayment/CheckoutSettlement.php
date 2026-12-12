<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * What became of a Connect checkout event.
 */
enum CheckoutSettlement
{
    /** The payment now matches the read-back checkout. */
    case Settled;
    /** No payment in this tenant and world holds the checkout. */
    case Unknown;
    /**
     * The checkout is ours, but the event's account, the world or the amount
     * does not match what ventPay stored (ADR 0012 14., B1): nothing changed.
     */
    case Mismatch;
    /**
     * Not ours yet, but it may be in a moment: an off-session charge on this
     * account is in flight and its answer is not recorded. The event is
     * retried, like an account not yet claimed (V4b review NIT).
     */
    case NotYet;
}
