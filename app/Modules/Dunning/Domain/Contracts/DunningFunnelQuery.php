<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain\Contracts;

use App\Modules\Dunning\Domain\DunningFunnel;
use Illuminate\Support\Carbon;

/**
 * Read-only: the dunning funnel for the dashboard. Tenant and mode scoped by
 * the connection, like every other read here.
 */
interface DunningFunnelQuery
{
    /**
     * Processes started in `[$from, $to)`, by where they are now.
     */
    public function between(Carbon $from, Carbon $to): DunningFunnel;
}
