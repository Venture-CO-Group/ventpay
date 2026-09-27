<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use Illuminate\Support\Carbon;

/**
 * The day of supply a billing document states — ONE answer, read by the tax
 * decision and by the fiscal document alike.
 *
 * It used to be two. The tax rate was asked for each line's own tax point
 * (for a flat fee, the period's FIRST day) while the invoice printed the
 * period's end as its fulfilment date: across a rate change the invoice said
 * "supplied on the 15th of August, at 19%" when the rate in force on that day
 * was 21% — a false statement on the fiscal document and underpaid VAT, with
 * nobody told (second reviewer, PR #63).
 *
 * A subscription is a continuous supply settled period by period (Áfa tv.
 * 58. §, directive art. 64): the day is the LAST day of the period served,
 * in the tenant's calendar. The period is half-open — `[start, end)` — so
 * the last day is the one before `end`; and the tenant's zone, because
 * midnight in Budapest is 23:00 the day before in UTC.
 */
final class SupplyDate
{
    public static function of(Carbon $periodEnd, string $timezone): string
    {
        return $periodEnd->copy()->subSecond()->setTimezone($timezone)->toDateString();
    }
}
