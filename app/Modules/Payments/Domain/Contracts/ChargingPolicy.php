<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

/**
 * May ventPay ask a gateway to move money right now?
 *
 * Yes with PAYMENTS_LIVE on. With it off, only in TEST MODE: the configured
 * gateway has a test mode and its credentials prove it (owner decision
 * 2026-10-12, HUMAN-QUEUE #109 b) — then a charge moves no real money and the
 * whole life cycle (renewal, failure, dunning, past_due) can be exercised.
 * Never on the Null driver: its "success" is not money.
 *
 * The one question every charging path asks, so billing and token orders
 * cannot disagree about it.
 */
interface ChargingPolicy
{
    public function mayCharge(): bool;
}
