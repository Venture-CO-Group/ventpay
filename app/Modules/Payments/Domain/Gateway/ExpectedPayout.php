<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use Illuminate\Support\Carbon;

/**
 * The day the provider's own payout schedule says a settled payment's money
 * leaves for the merchant's bank (M7.12).
 *
 * A DAY, not an instant, and not the day it lands at the bank: the provider's
 * schedule fixes the day the payout is created, and how long a bank takes
 * after that is the bank's. The value is read back from the provider; this
 * system holds no delay of its own to compute it from.
 */
final readonly class ExpectedPayout
{
    public Carbon $on;

    public function __construct(Carbon $on)
    {
        $this->on = $on->copy()->utc()->startOfDay();
    }
}
