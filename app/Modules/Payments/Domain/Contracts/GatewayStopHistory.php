<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\StopInterval;

/**
 * The tenant's gateway accounts' stop/resume history (HUMAN-QUEUE #95 b, e).
 * Row level security scopes this to the bound tenant, the same as every
 * other tenant-scoped read in this module.
 */
interface GatewayStopHistory
{
    /**
     * Every stop interval on record, oldest first is not guaranteed — callers
     * that need an order sort it themselves. An interval still open
     * (`resumedAt === null`) means the account is stopped right now.
     *
     * @return list<StopInterval>
     */
    public function intervals(): array;
}
