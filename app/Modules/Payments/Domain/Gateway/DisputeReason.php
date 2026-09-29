<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * Why a dispute was raised, in the core's own words (HUMAN-QUEUE #92 a).
 *
 * `disputes.reason` used to hold Stripe's own vocabulary — `fraudulent`,
 * `product_not_received` — straight from the provider, the same gap
 * `GatewayFailure` closed for a payment's decline code. It never reached the
 * public API or the outbox (the seventh prohibition held on its own), but an
 * unmapped provider term sitting in a domain column is still the provider's
 * word for the thing, not this system's — indistinguishable from a value a
 * SECOND provider would spell differently for the exact same reason, and
 * with no closed set to check a future value against.
 *
 * The case names read close to Stripe's own spelling for most of them —
 * unlike `GatewayFailure::CardStolen` (Stripe: `stolen_card`/`lost_card`),
 * chosen to prove independence by NOT matching. That was possible because a
 * decline code is Stripe's own invention. A dispute reason is not: every one
 * of these, `Other` aside, is a card network's own chargeback reason
 * CATEGORY — the same classification VISA, Mastercard and every acquirer
 * behind them already use, which Stripe (and any other processor sitting in
 * front of the same networks) merely reports rather than invents. Renaming
 * an industry-standard category to prove a translation layer exists would
 * make the translation harder to verify, not easier — what proves it is the
 * closed set, the explicit mapper (`StripeDisputeReasonMapper`) and the
 * `Other` fallback below, not a cosmetically different spelling.
 */
enum DisputeReason: string
{
    case Fraudulent = 'fraudulent';
    case Duplicate = 'duplicate';
    case ProductNotReceived = 'product_not_received';
    case ProductUnacceptable = 'product_unacceptable';
    case SubscriptionCanceled = 'subscription_canceled';
    case Unrecognized = 'unrecognized';
    case CreditNotProcessed = 'credit_not_processed';
    case CustomerInitiated = 'customer_initiated';
    case InsufficientFunds = 'insufficient_funds';
    case IncorrectAccountDetails = 'incorrect_account_details';
    case BankCannotProcess = 'bank_cannot_process';
    case DebitNotAuthorized = 'debit_not_authorized';
    case CheckReturned = 'check_returned';
    case General = 'general';

    /**
     * Anything a mapper has no reading for — a future network category, a
     * provider that never sent one, or (should it ever happen) a second
     * provider's own term this enum has not been taught yet. Never null:
     * a caller reading "no domain reason at all" and "an unmapped one" as
     * the same case would be exactly the gap #92 (a) exists to close.
     */
    case Other = 'other';
}
