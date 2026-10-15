<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\RevenueTrend;
use Illuminate\Support\Carbon;

interface RevenueTrendReport
{
    /**
     * Daily booked revenue for the `$days` UTC calendar days ending on
     * `$last` (inclusive).
     */
    public function daily(Carbon $last, int $days): RevenueTrend;
}
