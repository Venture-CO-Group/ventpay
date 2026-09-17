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

    /**
     * Whether a period spent in this state had a document raised for it.
     *
     * An allow-list with a reason on every arm, because the question decides
     * whether a plan change produces a credit — and a credit is money leaving.
     * Stated as "not terminal", the rule quietly said yes to `unpaid` and
     * `paused`, which nobody had decided and which are both wrong.
     *
     * This is the flag's provisional answer. The authority is the billing
     * document, and until M1.4 exists there is nothing to ask; BACKLOG carries
     * the swap.
     */
    public function hasDocumentForPeriod(): bool
    {
        return match ($this) {
            // Invoiced, full stop.
            self::Active => true,
            // The document exists and is waiting on a retry. A failed card
            // must not also mean a free month on the more expensive plan.
            self::PastDue => true,
            // A trial is the one period nobody is invoiced for.
            self::Trialing => false,
            // The first payment has not arrived. A downgrade here would
            // produce a net credit to somebody who has paid nothing — and
            // expireIncomplete() does not take it back.
            self::Incomplete => false,
            // Dunning is exhausted and the document is on its way to being
            // written off. Crediting against it credits twice.
            self::Unpaid => false,
            // Not because a paused period goes unbilled — since the clock
            // stops (M1.6) it is billed in full, just later. Because no phase
            // can open under a pause at all: changeNow() and preview() both
            // refuse one, so there is never a paused phase for proration to
            // measure. If HUMAN-QUEUE #19 ever allows a change while paused,
            // this answer has to be revisited with it.
            self::Paused => false,
            // Never invoiced again, so nothing recorded here can reach a
            // document.
            self::Canceled, self::IncompleteExpired => false,
        };
    }

    /**
     * Whether usage reported against this subscription can be recorded.
     *
     * Its own question, deliberately not `hasDocumentForPeriod()`. That one
     * answers "was a document raised for a period spent in this state", it
     * says of itself that it is a provisional answer pending M1.4, and it was
     * being used here to decide whether a POST that records money is allowed
     * — so the day it is swapped, `/v1/usage` would change behaviour with it,
     * silently.
     *
     * A TRIAL accrues. The customer is using the product, the usage is real,
     * and the reporter has nowhere else to put it — refused, the consumption
     * is simply lost. Whether a trial's accrued usage is ever charged is the
     * billing run's question, and the run does not raise documents for a
     * trialing period; when the trial converts, the usage is there and is
     * billed on the first real invoice.
     *
     * What cannot accrue is a subscription that has ended or was never
     * started: there is no price to charge the usage at, so a record would sit
     * in the table for ever and never reach an invoice.
     */
    public function accruesUsage(): bool
    {
        return match ($this) {
            self::Trialing, self::Active, self::PastDue => true,
            // Dunning gave up, the customer paused, or it is over. Nothing
            // here will ever be invoiced, so accepting a report would be a
            // promise we cannot keep.
            self::Unpaid, self::Paused, self::Canceled => false,
            // Never started: the first payment has not happened, and a
            // subscription that expires incomplete is one that never existed
            // as far as money is concerned.
            self::Incomplete, self::IncompleteExpired => false,
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Canceled || $this === self::IncompleteExpired;
    }
}
