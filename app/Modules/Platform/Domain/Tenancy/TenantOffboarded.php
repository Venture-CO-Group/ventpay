<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The tenant has left (M6.6c). Its records are kept; nobody new comes in.
 *
 * `Conflict`, not `Forbidden`: this is not about who is asking, it is about
 * the resource's own state (HUMAN-QUEUE #80 a) — the same shape as
 * `GatewayTakesNoNewCharges`. Retrying never helps until somebody reverses
 * the offboarding, which today nothing does.
 */
final class TenantOffboarded extends RuntimeException implements Conflict
{
    public function problemType(): string
    {
        return 'tenant-offboarded';
    }
}
