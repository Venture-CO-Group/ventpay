<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payout;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * One amount owed to one tenant, on its way out.
 */
final readonly class ScheduledPayout
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public Money $amount,
        public string $state,
        public ?Carbon $scheduledFor = null,
        public ?Carbon $paidAt = null,
    ) {}
}
