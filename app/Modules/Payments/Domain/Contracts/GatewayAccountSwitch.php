<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

/**
 * The owner's switch on a gateway account (HUMAN-QUEUE #71 b, owner decision
 * of 2026-09-28): off means no new charge and no new card; settlements,
 * refunds and disputes already under way carry on. An owner write, audited,
 * with the reason stated.
 */
interface GatewayAccountSwitch
{
    public function stopNewCharges(string $accountId, string $reason): void;

    public function resumeNewCharges(string $accountId, string $reason): void;

    /**
     * Makes this account the tenant's gateway for its world (owner decision,
     * 2026-11-01): new charges and new cards go through its provider; objects
     * made through another gateway stay with it (refunds, renewals of cards
     * saved there). At most one active account per tenant and world; an
     * owner write, audited, with the reason stated. Idempotent.
     *
     * @throws \InvalidArgumentException no such account in this tenant and world, or no reason
     */
    public function activate(string $accountId, string $reason): void;
}
