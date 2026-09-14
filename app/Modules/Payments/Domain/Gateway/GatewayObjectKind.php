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
}
