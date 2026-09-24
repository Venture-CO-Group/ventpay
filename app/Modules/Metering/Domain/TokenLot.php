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
    ) {}
}
