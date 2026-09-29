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
}
