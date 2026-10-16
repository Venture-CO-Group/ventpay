<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain\Contracts;

use App\Modules\Tax\Domain\ViesOutcome;

/**
 * A verification service that keeps what it was told, and can answer from that
 * record without asking again.
 *
 * For a read that must not leave the building — the next-invoice preview on a
 * customer's page (UI v2 U6) — where a page load calling the EU's service, and
 * writing a `vies_checks` row for it, would be a side effect of looking.
 * Separate from `Vies` on purpose: an adapter that never makes a network call
 * (the null driver, a test's stub) has no reason to implement it, and the
 * engine then asks it as usual.
 */
interface RemembersViesChecks
{
    /**
     * The latest SUCCESSFUL check on file for this number within the cache
     * window (`ventpay.tax.vies_cache_days`), or null. An "invalid" answer
     * never stands in: the number may have been corrected since.
     */
    public function lastValidCheck(string $vatNumber): ?ViesOutcome;
}
