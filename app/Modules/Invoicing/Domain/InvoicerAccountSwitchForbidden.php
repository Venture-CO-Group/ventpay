<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Switching which invoicer account issues new fiscal documents, on a REAL
 * provider (HUMAN-QUEUE #95 a, owner decision of 2026-10-01): forbidden until
 * HUMAN-QUEUE #22, with the null driver the one exception.
 *
 * A real provider's credential is one per install, from the environment
 * (HUMAN-QUEUE #22): every account row of that provider issues through the
 * exact same credential. "Activating" a different row does not reach a
 * different account at the provider — it only moves which row ventPay's own
 * fiscal serial range points at, while every row still issues on the one
 * credential this deployment has. Allowing the switch would let the screen
 * promise a separation that does not exist until per-account credentials do.
 */
final class InvoicerAccountSwitchForbidden extends RuntimeException implements Conflict
{
    public static function untilPerAccountCredentials(string $driver): self
    {
        return new self(
            "Switching the active invoicer account is forbidden for the '{$driver}' provider until "
            .'HUMAN-QUEUE #22 (per-account credentials); the null driver is the only exception.'
        );
    }

    public function problemType(): string
    {
        return 'invoicer-account-switch-forbidden';
    }
}
