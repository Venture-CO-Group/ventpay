<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain\Contracts;

use App\Modules\Fx\Domain\FxWatch;

/**
 * Read-only: how fresh and how jumpy the latest stored quotation is, for the
 * dashboard's alert. It judges nothing — `FxWatch` carries the facts and the
 * caller passes the thresholds from config.
 */
interface FxRateWatch
{
    /**
     * The latest quotation on or before `$onDate` and the one before it, or
     * null when there is none (or no publisher is configured).
     */
    public function watch(string $currency, string $onDate): ?FxWatch;
}
