<?php

declare(strict_types=1);

namespace App\Console\Commands;

use RuntimeException;

/**
 * Live subscriptions found under the tenant's lock during an offboarding: the
 * whole of it rolls back, the access taken included (M6.6c).
 */
final class LiveSubscriptions extends RuntimeException
{
    public function __construct(public readonly int $count)
    {
        parent::__construct("{$count} live subscription(s)");
    }
}
