<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

/**
 * The subscription lifecycle of specifikáció 9.1.
 *
 * Entitlement and billability are answered by the state itself rather than by
 * separate columns. Two fields that can disagree will eventually disagree, and
 * then nobody can say which one the customer is entitled to.
 */
enum SubscriptionState: string
{
    /** Created, first payment still pending. No entitlement yet. */
    case Incomplete = 'incomplete';

    /** The first payment never arrived. */
    case IncompleteExpired = 'incomplete_expired';

    /** Inside a trial: full entitlement, no billing. */
    case Trialing = 'trialing';

    case Active = 'active';

    /** Payment failed and dunning is running; entitlement survives the grace period. */
    case PastDue = 'past_due';

    /** Dunning is exhausted. Entitlement is withdrawn. */
    case Unpaid = 'unpaid';

    case Paused = 'paused';

    case Canceled = 'canceled';

    /**
     * Whether the customer may use what they subscribed to.
     *
     * `past_due` says yes: the specification keeps entitlement through the
     * grace period, and cutting someone off on the first failed charge — a
     * card expiring, a bank declining once — costs more than the few days of
     * service does.
     */
    public function grantsEntitlement(): bool
    {
        return match ($this) {
            self::Trialing, self::Active, self::PastDue => true,
            // Paused is configurable per tenant and defaults to no
            // entitlement; the default is what this answers.
            self::Paused, self::Incomplete, self::IncompleteExpired, self::Unpaid, self::Canceled => false,
        };
    }

    /**
     * Whether the billing run should produce a document for it.
     *
     * A trial bills nothing — that is what makes it a trial — and past_due is
     * waiting on a payment for the period it already has, not owed another.
     */
    public function isBillable(): bool
    {
        return $this === self::Active;
    }

    public function isTerminal(): bool
    {
        return $this === self::Canceled || $this === self::IncompleteExpired;
    }
}
