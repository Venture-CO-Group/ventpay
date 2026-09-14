<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain\Contracts;

use App\Modules\Fx\Domain\StoredRate;

/**
 * The stored quotations, and the daily loading of them.
 *
 * Separate from `Fx` because they are different jobs at different times: one
 * is a scheduled fetch that talks to a central bank, the other is arithmetic
 * that must never talk to anybody. A converter that could fetch would fetch on
 * the request path the first time a rate was missing.
 */
interface FxRates
{
    /**
     * Fetches and stores one day's quotations.
     *
     * Idempotent: the same day loaded twice leaves one row per currency.
     *
     * @return int how many quotations were newly stored
     */
    public function load(string $quoteDate): int;

    /**
     * The quotation that applies on a day: that day's, or the newest before
     * it.
     *
     * Null when the currency has no quotation at all. A weekend or a holiday
     * is not a gap — the previous business day's quotation applies, marked
     * stale so the caller knows which day it really is.
     */
    public function applicableOn(string $currency, string $onDate): ?StoredRate;
}
