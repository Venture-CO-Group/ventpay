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
     * Idempotent in the sense that matters: the same day loaded twice with the
     * same figures stores nothing the second time. Not "one row per currency" —
     * a publisher may correct a day, and a correction is a further observation
     * rather than an edit, so several rows for one day and currency are the
     * normal state and an implementation must not enforce otherwise.
     *
     * @return int how many quotations were newly stored
     */
    public function load(string $quoteDate): int;

    /**
     * The quotation that applies on a day: that day's, or the newest before
     * it.
     *
     * Null when the currency has no quotation at all. A weekend or a holiday is
     * not a gap — the previous business day's quotation applies, and the
     * returned row carries its own day, so the caller can see it is not the day
     * asked for. (Whether that counts as stale is the converter's decision, not
     * this one's: the threshold lives there.)
     *
     * Where several observations exist for a day, the one whose reading is
     * newest applies — not the one whose row was written last.
     */
    public function applicableOn(string $currency, string $onDate): ?StoredRate;

    /**
     * One stored quotation by its id (UI v2 U6: "which rate was this
     * converted at"). Null when the id names none. Ignores the configured
     * source: a quotation a document cites stays readable whatever the
     * deployment publishes from today.
     */
    public function find(string $rateId): ?StoredRate;
}
