<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use App\Modules\Payments\Domain\Gateway\GatewayFailure;

/**
 * What dunning does about one failure (specifikáció 15.1).
 *
 * Derived from the gateway's own classification rather than restated here, so
 * that a new provider adapter teaches the system once. What this enum adds is
 * the dunning-side reading of it: three different kinds of stopping, which
 * matter because they call for three different acts.
 */
enum DunningDecision
{
    /** Something may change by itself. Ask again on the schedule. */
    case Retry;

    /**
     * Nothing changes until the customer does something — a new card, an
     * on-session confirmation. Scheduled attempts stop: a silent retry against
     * a card that needs the cardholder present fails the same way, four times,
     * and each failure is another mark on their account.
     */
    case AskCustomer;

    /**
     * Stop, and remove the stored method now. Zero retries alone would leave
     * the token on file for the next renewal to try — the forbidden retry,
     * arriving a month later.
     */
    case StopAndDetach;

    /** Stop. Asking again sends the same request and gets the same answer. */
    case StopFinal;

    public static function forFailure(GatewayFailure $failure): self
    {
        // Order matters: a stolen card also needs the customer, and detaching
        // is the part that must not be skipped.
        return match (true) {
            $failure->mustDetach() => self::StopAndDetach,
            $failure->isRetryable() => self::Retry,
            $failure->needsCustomer() => self::AskCustomer,
            default => self::StopFinal,
        };
    }

    public function schedulesAnotherAttempt(): bool
    {
        return $this === self::Retry;
    }
}
