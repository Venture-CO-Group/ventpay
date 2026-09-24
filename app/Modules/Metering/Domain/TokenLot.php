<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use Illuminate\Support\Carbon;

/**
 * A purchase with tokens still in it: its amount less what consumptions and
 * expiries have taken from it — the allocations that make FIFO expiry a fact.
 */
final readonly class TokenLot
{
    public function __construct(
        public int $purchased,
        public int $remaining,
        public ?Carbon $expiresAt,
        public Carbon $purchasedAt,
        /**
         * Past its expiry and not yet swept. The tokens are still there — the
         * write side would use them — but the lot is waiting for a write-off,
         * and a failed sweep leaves it waiting silently unless the screen says so.
         */
        public bool $expired = false,
    ) {}
}
