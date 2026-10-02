<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\StopInterval;

/**
 * The tenant's gateway accounts' stop/resume history (HUMAN-QUEUE #95 b, e).
 * Row level security scopes this to the bound tenant, the same as every
 * other tenant-scoped read in this module — and the implementation further
 * scopes it to the account(s) of the provider this deployment actually
 * charges through (PR #101 review, BLOCKING B2): a stop on an account of
 * a different provider never affected a single charge here.
 */
interface GatewayStopHistory
{
    /**
     * Every stop interval on record. The ORDER IS NOT GUARANTEED — callers
     * that need one sort it themselves. An interval still open
     * (`resumedAt === null`) means the account is stopped right now.
     *
     * @return list<StopInterval>
     */
    public function intervals(): array;
}
