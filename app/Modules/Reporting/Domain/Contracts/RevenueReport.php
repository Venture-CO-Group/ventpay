<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\RevenueSnapshot;
use Illuminate\Support\Carbon;

/**
 * The run rate, read-only (specifikáció 18.1, 20.1).
 *
 * There is no write here and there will not be one: a report that can write is
 * a report that will, and the first time it does the number it shows will be
 * the number it caused.
 */
interface RevenueReport
{
    public function asOf(Carbon $moment): RevenueSnapshot;
}
