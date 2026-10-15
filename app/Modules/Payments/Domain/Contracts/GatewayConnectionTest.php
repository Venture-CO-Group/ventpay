<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Platform\Domain\ConnectionOutcome;

/**
 * The owner's "connection test" on one gateway account (UI v2 U8).
 *
 * Runs a harmless authenticated read through the gateway, records the outcome
 * with a timestamp on the account, and audits it. `finance` or higher.
 */
interface GatewayConnectionTest
{
    /**
     * @throws \InvalidArgumentException when the account is not one of the bound world's
     */
    public function run(string $accountId): ConnectionOutcome;
}
