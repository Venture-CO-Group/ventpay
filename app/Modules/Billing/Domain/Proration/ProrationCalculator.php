<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Proration;

use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\PeriodNotCurrent;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * What a mid-period plan change costs (specifikáció 9.2).
 *
 * The one calculator. A preview that computed the same thing separately would
 * agree until the day it did not, and the customer would have been shown the
 * cheaper of the two.
 *
 * Two lines, never one. A net difference hides which plan the money belongs
 * to, and the two sides carry different tax points — the credit reverses a
 * transaction from the start of the period, the charge is happening today. A
 * single netted line cannot be taxed correctly and cannot be reversed later.
 *
 * Calendar days in the tenant's timezone, because that is what the customer
 * counts. Elapsed hours would make a March change cost differently from an
 * April one for reasons nobody can explain at the counter.
 */
final class ProrationCalculator
{
    public function planChange(
        Period $period,
        Carbon $changeAt,
        Money $oldAmount,
        Money $newAmount,
        string $timezone,
        ?string $oldPlanVersionId = null,
        ?string $newPlanVersionId = null,
        // Two quantities, because a change can move the seat count as well as
        // the plan: the credit is for what was bought, the charge for what is
        // being bought.
        int $oldQuantity = 1,
        int $newQuantity = 1,
        // Where the service actually ended, when that is before the period's
        // end — an immediate cancellation (M6.5, HUMAN-QUEUE #20). The change
        // is then prorated from the change to HERE, but a day is still priced
        // from the whole period: a customer who left early does not pay more
        // per day for the days they had.
        ?Carbon $servedEnd = null,
        // Whether each side's amount is a GROSS price (M7.4). The credit carries
        // the old plan's, the charge the new plan's: a change from a net price
        // to a gross one has one of each, and the document taxes each its way.
        TaxBehavior $oldBehavior = TaxBehavior::Exclusive,
        TaxBehavior $newBehavior = TaxBehavior::Exclusive,
    ): ProrationResult {
        if (! $oldAmount->currency->is($newAmount->currency)) {
            throw new InvalidArgumentException('A plan change cannot cross currencies.');
        }

        if ($changeAt->lessThan($period->start) || $changeAt->greaterThan($period->end)) {
            // A conflict rather than a bad request: nothing the caller sent is
            // wrong. The subscription's period has not been rolled forward —
            // a late renewal sweep, a past_due subscription — and that is
            // server-side state, not a parameter.
            throw new PeriodNotCurrent($period->start, $period->end);
        }

        $total = $period->days($timezone);
        $remaining = $this->remainingDays($period, $changeAt, $timezone);

        if ($servedEnd !== null) {
            return $this->withinServedWindow(
                $period, $changeAt, $servedEnd, $oldAmount, $newAmount, $timezone,
                $total, $remaining, $oldPlanVersionId, $newPlanVersionId, $oldQuantity, $newQuantity,
                $oldBehavior, $newBehavior,
            );
        }

        if ($remaining === 0 || $total === 0) {
            // Nothing left to prorate: the change takes effect with the next
            // period, and that period is billed in full.
            return new ProrationResult([], $oldAmount->currency);
        }

        $used = $total - $remaining;

        return new ProrationResult([
            new ProrationLine(
                kind: ProrationLineKind::Credit,
                // Negative, and the same split as the charge: allocate divides
                // the whole amount into used and unused parts that add back to
                // it exactly, so no rounding remainder is invented or lost.
                amount: $this->share($oldAmount, $used, $remaining)->negate(),
                days: $remaining,
                proratedAt: $changeAt,
                // The original transaction happened when the period began, so
                // that is the day whose rate reverses it.
                //
                // TODO M3: the real tax point is the original document line's
                // fulfilment date, which is usually the period start but not
                // by definition — a first period after a trial, or a corrected
                // document, moves it. When billing_document_lines exist, this
                // has to come from the line being reversed.
                taxPointAt: $period->start,
                periodStart: $period->start,
                periodEnd: $period->end,
                quantity: $oldQuantity,
                planVersionId: $oldPlanVersionId,
                taxBehavior: $oldBehavior,
            ),
            new ProrationLine(
                kind: ProrationLineKind::Debit,
                amount: $this->share($newAmount, $used, $remaining),
                days: $remaining,
                proratedAt: $changeAt,
                taxPointAt: $changeAt,
                periodStart: $period->start,
                periodEnd: $period->end,
                quantity: $newQuantity,
                planVersionId: $newPlanVersionId,
                taxBehavior: $newBehavior,
            ),
        ], $oldAmount->currency);
    }

    /**
     * A change inside a window cut short: credit and charge for the days from
     * the change to the served end, priced from the whole period.
     *
     * As a DIFFERENCE OF PREFIXES: the part of an amount for the first d days
     * is `allocate([d, total - d])[0]` — the same split the served recurring
     * line uses — and a stretch [b, u) is prefix(u) − prefix(b). The pieces
     * then telescope: a plan's lines add up to exactly one rounding of its
     * days in force, the same figure the unshortened path gives for them. A
     * three-way split rounded each piece independently and let a customer who
     * left early pay a forint more or less for the same served day (PR #78
     * review, measured: 9 990 HUF, one day, 323 against 322).
     */
    private function withinServedWindow(
        Period $period,
        Carbon $changeAt,
        Carbon $servedEnd,
        Money $oldAmount,
        Money $newAmount,
        string $timezone,
        int $total,
        int $remaining,
        ?string $oldPlanVersionId,
        ?string $newPlanVersionId,
        int $oldQuantity,
        int $newQuantity,
        TaxBehavior $oldBehavior,
        TaxBehavior $newBehavior,
    ): ProrationResult {
        if ($servedEnd->lessThan($changeAt) || $servedEnd->greaterThan($period->end)) {
            // A served end before the change would credit days nobody had; one
            // after the period would charge for a window that is the next
            // period's.
            throw new InvalidArgumentException('The served end has to be between the change and the end of the period.');
        }

        $served = $this->remainingDays(new Period($period->start, $servedEnd), $changeAt, $timezone);

        if ($served === 0 || $total === 0) {
            return new ProrationResult([], $oldAmount->currency);
        }

        $before = $total - $remaining;
        $prefix = fn (Money $amount, int $days): Money => $amount->allocate([$days, $total - $days])[0];
        $stretch = fn (Money $amount): Money => $prefix($amount, $before + $served)->minus($prefix($amount, $before));

        return new ProrationResult([
            new ProrationLine(
                kind: ProrationLineKind::Credit,
                amount: $stretch($oldAmount)->negate(),
                days: $served,
                proratedAt: $changeAt,
                taxPointAt: $period->start,
                periodStart: $period->start,
                periodEnd: $servedEnd,
                quantity: $oldQuantity,
                planVersionId: $oldPlanVersionId,
                taxBehavior: $oldBehavior,
            ),
            new ProrationLine(
                kind: ProrationLineKind::Debit,
                amount: $stretch($newAmount),
                days: $served,
                proratedAt: $changeAt,
                taxPointAt: $changeAt,
                periodStart: $period->start,
                periodEnd: $servedEnd,
                quantity: $newQuantity,
                planVersionId: $newPlanVersionId,
                taxBehavior: $newBehavior,
            ),
        ], $oldAmount->currency);
    }

    /**
     * The unused part of an amount, split by days.
     *
     * Through allocate rather than a multiplication: the two parts of a
     * largest-remainder allocation add back to the whole exactly, which is
     * what makes an upgrade followed by an immediate downgrade come to zero
     * instead of a forint one way or the other.
     */
    private function share(Money $amount, int $usedDays, int $remainingDays): Money
    {
        [, $unused] = $amount->allocate([$usedDays, $remainingDays]);

        return $unused;
    }

    /**
     * Calendar days from the change to the end of the period.
     */
    private function remainingDays(Period $period, Carbon $changeAt, string $timezone): int
    {
        $change = $changeAt->copy()->setTimezone($timezone)->startOfDay();
        $end = $period->end->copy()->setTimezone($timezone)->startOfDay();

        return max(0, (int) round($change->diffInDays($end)));
    }
}
