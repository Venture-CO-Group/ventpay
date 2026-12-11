<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;

/**
 * Where a merchant's provider account stands (ADR 0012 1., 3.4). Derived from
 * the account as the provider reports it on read-back — never from a webhook
 * payload (4th prohibition) and never written by hand.
 *
 * `rejected` and `disconnected` are final for that account: a rejected one
 * is closed by the provider, a disconnected one was detached by the merchant
 * from the platform (full Dashboard, owner decision 2026-12-11, #147).
 */
enum MerchantStatus: string
{
    case NotStarted = 'not_started';
    case InProgress = 'in_progress';
    case PendingVerification = 'pending_verification';
    case Active = 'active';
    case Restricted = 'restricted';
    case Rejected = 'rejected';
    case Disconnected = 'disconnected';

    public static function of(ConnectedAccountState $account): self
    {
        if ($account->disconnected) {
            return self::Disconnected;
        }

        if ($account->rejected) {
            return self::Rejected;
        }

        if ($account->chargesEnabled && $account->payoutsEnabled && $account->pastDue === []) {
            return self::Active;
        }

        if ($account->submitted) {
            // Submitted and still not chargeable: either the provider checks
            // what was handed in, or something it holds back on.
            // A provider that names "verification pending" as the reason it
            // holds back is the same fact as no reason at all (Connect V3a).
            return $account->currentlyDue === [] && $account->pastDue === []
                && ($account->disabledReason === null || $account->disabledReason === DisabledReason::VerificationPending)
                ? self::PendingVerification
                : self::Restricted;
        }

        return $account->started ? self::InProgress : self::NotStarted;
    }

    public function isFinal(): bool
    {
        return $this === self::Rejected || $this === self::Disconnected;
    }
}
