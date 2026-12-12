<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * What kind of thing a provider reference names.
 *
 * Stored rather than parsed out of the reference: `pi_` and `re_` are Stripe's
 * naming habit, not a promise, and the next provider has its own.
 */
enum GatewayObjectKind: string
{
    case PaymentIntent = 'payment_intent';
    case Refund = 'refund';
    case Dispute = 'dispute';
    /** A hosted checkout page (HUMAN-QUEUE #119). */
    case CheckoutSession = 'checkout_session';
    /** A card saved for later, on the hosted checkout or the card-replacement page. */
    case SetupIntent = 'setup_intent';
    /**
     * The provider-side customer. Never synced on its own: claimed so that a
     * card saved on the provider's own page — whose reference is new to us —
     * can be traced to the tenant through the customer it belongs to.
     */
    case Customer = 'customer';
    /**
     * A merchant's connected account (Connect V3b, ADR 0012 11.). Claimed when
     * ventPay creates the account — the only way a Connect event finds its
     * tenant; the event's own fields (metadata included) never do.
     */
    case ConnectedAccount = 'connected_account';
}
