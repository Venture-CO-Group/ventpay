<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * The gateway-agnostic payment state machine (specifikáció 12.2).
 *
 * A provider's own status names never reach the core: the adapter maps onto
 * these, and a consumer app that sees `stripe` anywhere has found a bug.
 */
enum PaymentIntentStatus: string
{
    case RequiresPaymentMethod = 'requires_payment_method';
    case RequiresConfirmation = 'requires_confirmation';
    case RequiresAction = 'requires_action';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    /**
     * The provider did not tell us what happened.
     *
     * A timeout, a 502 from an edge, a connection that died mid-request. The
     * charge may well have gone through — the one thing we know is that we do
     * not know, and the only honest answer is neither success nor failure.
     *
     * Calling it failed is the expensive mistake: the caller then treats the
     * document as unpaid and tries again, and the customer is charged twice.
     * Resolved by asking the provider (specifikáció 12.5), never by guessing.
     */
    case Unknown = 'unknown';

    public function isFinal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Canceled], true);
    }

    /**
     * Whether the outcome is established at all.
     *
     * Separate from `isFinal()`: an unknown outcome is not final — it will be
     * resolved — but it is also not a state anything may act on.
     */
    public function isKnown(): bool
    {
        return $this !== self::Unknown;
    }
}
