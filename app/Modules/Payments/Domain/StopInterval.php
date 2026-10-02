<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain;

use Illuminate\Support\Carbon;

/**
 * One stretch during which a gateway account took no new charges
 * (HUMAN-QUEUE #95 b, e). `resumedAt` null means the account is stopped
 * right now — still open, with no end yet.
 */
final readonly class StopInterval
{
    public function __construct(
        public Carbon $stoppedAt,
        public ?Carbon $resumedAt = null,
    ) {}
}
