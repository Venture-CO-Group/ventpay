<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\SubscriptionsSnapshot;
use Illuminate\Support\Carbon;

/**
 * The subscription base and its movement, read-only (specifikáció 18.1).
 */
interface SubscriptionsReport
{
    public function between(Carbon $from, Carbon $to): SubscriptionsSnapshot;
}
