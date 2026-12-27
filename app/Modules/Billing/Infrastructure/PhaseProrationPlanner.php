<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\PeriodFigures;
use App\Modules\Billing\Domain\Proration\PeriodNotOnBoundary;
use App\Modules\Billing\Domain\Proration\ProrationCalculator;
use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\PriceRef;
use App\Modules\Catalog\Domain\Pricing\NotProratableByDay;
use App\Modules\Catalog\Domain\Pricing\SeatQuantity;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\PeriodNotCurrent;
use App\Modules\Subscriptions\Domain\PlanOfAnotherProduct;
use App\Modules\Subscriptions\Domain\SubscriptionPaused;
use App\Modules\Subscriptions\Domain\SubscriptionPhaseRef;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Proration read off the subscription's phases.
 *
 * The phases record which plan version was in force for which stretch, so they
 * are what the billing run reads when it makes the document — and reading the
 * same rows for the preview is what keeps the two answers identical. Nothing
 * is stored: both paths derive the figures from the same source with the same
 * calculator.
 *
 * Everything it needs arrives through contracts. Querying subscription_phases
 * here would be the module boundary crossing that the subscription service's
 * own comments warn about, and it would hide the fact that a phase carries a
 * quantity.
 */
final class PhaseProrationPlanner implements ProrationPlanner
{
    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly Catalogue $catalogue,
        private readonly PriceResolver $prices,
        private readonly Currencies $currencies,
        private readonly Tenants $tenants,
        private readonly ProrationCalculator $calculator,
        private readonly Coupons $coupons,
        private readonly DocumentTax $tax,
    ) {}

    public function discountsApply(string $subscriptionId): bool
    {
        // Proration works from the catalogue's list price, and that is not an
        // omission: specifikáció 10.3 makes the discount its own line on the
        // document rather than a changed unit price, so composing the two is
        // the billing run's job. What would be wrong is letting a consumer
        // print these amounts as "what you will be charged" while a coupon is
        // live — so the response says so, and says only that: a count would
        // invite the consumer to work the figure out itself, and nothing in
        // /v1 would let it do that correctly.
        return $this->coupons->grantsFor($subscriptionId) !== [];
    }

    /**
     * An empty line list answers zero and determined without asking the tax engine: nothing to tax.
     */
    public function periodFigures(string $subscriptionId, ProrationResult $result): PeriodFigures
    {
        $listed = $result->net();

        if ($result->lines === []) {
            return new PeriodFigures($listed, true, $listed);
        }

        $hasGross = array_filter($result->lines, fn ($line): bool => $line->taxBehavior->isInclusive()) !== [];

        $periodEnd = array_reduce($result->lines, fn (?Carbon $latest, $line): Carbon => $latest === null || $line->periodEnd->greaterThan($latest) ? $line->periodEnd : $latest);

        $assessed = $this->tax->assess(
            $this->subscriptions->find($subscriptionId)->customerId,
            $listed,
            array_map(fn ($line): array => [
                'amount' => $line->amount,
                'tax_point_at' => $line->taxPointAt,
                'inclusive' => $line->taxBehavior->isInclusive(),
            ], $result->lines),
            $periodEnd,
            Date::now(),
            // A preview never asks the VIES service from a page load.
            withoutNetwork: true,
        );

        $decided = $assessed->decision !== null;

        return new PeriodFigures(
            // Net-priced lines are their own net: nothing is extracted, so an undecided tax does not
            // make their net undetermined (the pre-existing `period_net_determined` semantics).
            $hasGross ? $assessed->subtotal($listed) : $listed,
            ! $hasGross || $decided,
            // The document's net plus all of its tax: for gross lines the tax is inside `$listed`
            // already and is added back to the extracted net, for net lines it is added on top.
            $decided ? $assessed->subtotal($listed)->plus($assessed->tax) : null,
        );
    }

    public function preview(string $subscriptionId, string $planVersionId, ?int $quantity = null): ProrationResult
    {
        $subscription = $this->subscriptions->find($subscriptionId);

        if ($subscription->state === SubscriptionState::Paused) {
            // The same refusal changeNow() makes, and for the same reason:
            // /preview answering with a price for a change /change refuses is
            // the shape every one of these bugs has taken.
            throw SubscriptionPaused::cannotChangePlan($subscriptionId);
        }

        if ($subscription->state->hasDocumentForPeriod()
            && ! $subscription->currentPeriodEnd->greaterThan(Date::now())) {
            // The same boundary test changeNow() applies, to the microsecond.
            // The calculator's own check is `greaterThan(period->end)`, which
            // lets the exact boundary through so that a change scheduled for
            // it prorates to nothing — right there, wrong here, and the gap
            // showed up as /preview answering "free" where /change answers
            // 409.
            throw new PeriodNotCurrent($subscription->currentPeriodStart, $subscription->currentPeriodEnd);
        }

        if ($subscription->state->isTerminal()) {
            // A terminal subscription cannot change plan at all, and /change
            // says so. Answering 200 with an empty line list here reads as
            // "this change is free" — the one reading a customer would act on.
            throw ForbiddenTransition::between($subscription->state, $subscription->state);
        }

        if (! $this->catalogue->version($planVersionId)->isPublished()) {
            // Showing a price for a draft would be showing a change that
            // /change then refuses.
            throw new InvalidArgumentException(
                "Plan version {$planVersionId} is not published, so nothing can move onto it."
            );
        }

        $products = $this->catalogue->productKeysOf([$subscription->planVersionId, $planVersionId]);

        if (($products[$subscription->planVersionId] ?? null) !== ($products[$planVersionId] ?? null)) {
            // The refusal changeNow() makes, in the same place.
            throw PlanOfAnotherProduct::make($subscriptionId, $planVersionId);
        }

        // The same plan version is a seat-only change (v1.33.0) — priced by the
        // same proration, and refused in the same words and order as
        // changeNow() when there is nothing to change: no quantity, or the
        // seats the subscription already has. Asked after publication and
        // before pricing, as ever, so the two endpoints cannot answer one
        // request two ways.
        $seatOnly = $subscription->planVersionId === $planVersionId;

        if ($seatOnly && ($quantity === null || $quantity === $this->subscriptions->quantityOf($subscriptionId))) {
            throw new InvalidArgumentException('That subscription is already on this plan version.');
        }

        $this->assertQuantity($quantity);

        // The seats the change would leave the subscription on are asked of
        // the target price, as changeNow() asks them, at the same point — a
        // quantity /change refuses is not priced. Every change, not only a
        // seat-only one (HUMAN-QUEUE #172, v1.34.1): a flat or metered price
        // carries one, and an omitted quantity inherits the seats it has.
        SeatQuantity::assertAllowed($this->prices->resolve(
            $planVersionId,
            $subscription->currency,
            $subscription->billingInterval,
            $subscription->intervalCount,
            null,
            $this->subscriptions->fxPinForChange($subscriptionId, $planVersionId),
        )->price->definition, $quantity ?? $this->subscriptions->quantityOf($subscriptionId));

        // Both sides, the same as changeNow() asks before it writes.
        //
        // This was taken out once on the measurement that removing it failed
        // no test, and that measurement was wrong about what it meant:
        // priceOf() only sees a pair the loop reaches, and the loop leaves
        // early on a phase that does not prorate — every trial — and at a
        // boundary. So during a trial the preview answered 200 with an empty
        // line list, which reads as "this change is free", while /change
        // refused the same request. The missing test, not the missing need,
        // was what the measurement found.
        foreach ([$planVersionId, $subscription->planVersionId] as $version) {
            $this->assertProratable($this->prices->resolve(
                $version,
                $subscription->currency,
                $subscription->billingInterval,
                $subscription->intervalCount,
                null,
                $this->subscriptions->fxPinForChange($subscriptionId, $version),
            )->price);
        }

        $phases = $this->phases($subscription);
        $last = $phases === [] ? null : $phases[count($phases) - 1];

        $hypothetical = new SubscriptionPhaseRef(
            planVersionId: $planVersionId,
            // The seats the subscription already has, unless the caller is
            // asking about a different number.
            quantity: $quantity ?? ($last === null ? 1 : $last->quantity),
            startedAt: Date::now(),
            // The same question the written phase answers, asked at the same
            // moment the real change would be recorded at.
            prorates: $subscription->proratesAt(Date::now()),
            // The pin the written phase would get, from the rule the change
            // itself asks — so the preview prices the phase it is previewing.
            priceCountry: $this->subscriptions->priceCountryForChange($subscriptionId, $planVersionId),
            // A seat change keeps the derived price its phase carries; another
            // version is derived afresh when priced (HUMAN-QUEUE #178 (e)).
            fxPin: $this->subscriptions->fxPinForChange($subscriptionId, $planVersionId),
        );

        return $this->prorateAcross($subscription, [...$phases, $hypothetical], $this->currentPeriod($subscription));
    }

    public function forRecordedChange(string $subscriptionId, ?Period $period = null): ProrationResult
    {
        $subscription = $this->subscriptions->find($subscriptionId);

        // The period is a parameter because the billing run invoices the one
        // that is closing, and by the time it reads this the subscription may
        // already have rolled into the next — in which case defaulting to
        // "current" would answer about the wrong month and say nothing about
        // having done so.
        $period ??= $this->currentPeriod($subscription);

        $this->assertRealPeriod($subscription, $period);

        return $this->prorateAcross($subscription, $this->phases($subscription, $period), $period);
    }

    public function forServedWindow(string $subscriptionId, Period $period, Carbon $servedEnd): ProrationResult
    {
        $subscription = $this->subscriptions->find($subscriptionId);

        $this->assertRealPeriod($subscription, $period);

        // Tied to what happened, not only to the period: a served end the
        // subscription did not reach would price a window as believable as a
        // real one. The run passes the served end it closes on — the end of
        // service, or a pause that started earlier.
        if (! $servedEnd->greaterThan($period->start)
            || $servedEnd->greaterThan($period->end)
            || $servedEnd->greaterThan($subscription->servedThrough())) {
            throw new PeriodNotOnBoundary($subscription->id, new Period($period->start, $servedEnd));
        }

        // The phases of the SERVED window: a change recorded after the service
        // ended has nothing to prorate.
        $phases = $this->subscriptions->phasesIn($subscriptionId, $period->start, $servedEnd);

        return $this->prorateAcross($subscription, $phases, $period, $servedEnd);
    }

    /**
     * @return list<SubscriptionPhaseRef>
     */
    private function phases(SubscriptionRef $subscription, ?Period $period = null): array
    {
        $period ??= $this->currentPeriod($subscription);

        return $this->subscriptions->phasesIn($subscription->id, $period->start, $period->end);
    }

    /**
     * The calculator prices whatever window it is handed, and a made-up one
     * comes back looking exactly like a real answer. Since the caller chooses
     * the window, an off-by-a-day period would invoice a wrong amount with
     * nothing to notice. Two windows are real: the period the subscription is
     * in, and the one it just left — which is the one the billing run is
     * closing.
     */
    public function forLastRecordedChange(string $subscriptionId): ProrationResult
    {
        $subscription = $this->subscriptions->find($subscriptionId);

        $phases = $this->subscriptions->phasesIn(
            $subscriptionId,
            $subscription->currentPeriodStart->copy()->subYears(2),
            $subscription->currentPeriodEnd,
        );

        $at = $phases === []
            ? $subscription->currentPeriodStart
            : $phases[count($phases) - 1]->startedAt;

        $closing = $this->closingPeriod($subscription);

        if (! $at->lessThan($subscription->currentPeriodStart) || $closing === null) {
            return $this->forRecordedChange($subscriptionId);
        }

        // The subscription rolled forward between the change and this read.
        // The change is in the period that just closed, which is the one the
        // billing run will invoice it on.
        return $this->forRecordedChange($subscriptionId, $closing);
    }

    /**
     * The window that closed when the subscription last rolled, or null.
     *
     * Read, not derived. Walking one interval back from the anchor is right
     * only while every period is the same length: a pause stretches one and a
     * trial's end re-anchors onto its own end, and after either the derived
     * window is one the subscription never had. Measured before this was
     * stored: a real 61-day window came back as 30 days, and the same recorded
     * change read as 11 366 HUF where the document carried 5 590.
     *
     * Null in the first period — there is nothing behind it — where the
     * derived version invented a window from before the subscription existed.
     */
    private function closingPeriod(SubscriptionRef $subscription): ?Period
    {
        if ($subscription->previousPeriodStart === null) {
            return null;
        }

        return new Period($subscription->previousPeriodStart, $subscription->currentPeriodStart);
    }

    private function assertProratable(PriceRef $price): void
    {
        if (! $price->definition->model->isProratableByDay() || $price->amount === null) {
            throw new NotProratableByDay($price->planVersionId, $price->definition->model);
        }
    }

    /**
     * The same floor the change enforces.
     *
     * This is a Domain contract, so a console script or another module
     * reaches it without passing the HTTP validator — and a zero quantity
     * came back as a 16 000 HUF credit against a charge of nothing, while a
     * negative one invented a 176 000 HUF credit outright.
     */
    private function assertQuantity(?int $quantity): void
    {
        if ($quantity !== null && $quantity < 1) {
            throw new InvalidArgumentException('A plan change needs a quantity of at least one.');
        }
    }

    private function assertRealPeriod(SubscriptionRef $subscription, Period $period): void
    {
        if ($period->end->equalTo($subscription->currentPeriodEnd)
            && $period->start->equalTo($subscription->currentPeriodStart)) {
            return;
        }

        // The recorded window, not merely "ends where the current one starts":
        // a window stretched back a year ends there too, and came back priced
        // at a tenth of the right amount with nothing marking it as fiction.
        $closing = $this->closingPeriod($subscription);

        if ($closing !== null
            && $period->start->equalTo($closing->start)
            && $period->end->equalTo($closing->end)) {
            return;
        }

        throw new PeriodNotOnBoundary($subscription->id, $period);
    }

    private function currentPeriod(SubscriptionRef $subscription): Period
    {
        return new Period($subscription->currentPeriodStart, $subscription->currentPeriodEnd);
    }

    /**
     * Every boundary inside the period, not just the last one.
     *
     * A customer who moves Pro → Business → Enterprise in one month owes three
     * figures, not one: taking only the final pair hands them the middle
     * plan's difference for free, or charges it twice, depending which way
     * they moved.
     *
     * @param  list<SubscriptionPhaseRef>  $phases
     */
    private function prorateAcross(SubscriptionRef $subscription, array $phases, Period $period, ?Carbon $servedEnd = null): ProrationResult
    {
        $currency = $this->currencies->get($subscription->currency);
        $timezone = $this->tenants->timezone();
        $lines = [];

        for ($i = 1; $i < count($phases); $i++) {
            $previous = $phases[$i - 1];
            $current = $phases[$i];

            if ($current->startedAt->lessThanOrEqualTo($period->start)) {
                // Not a mid-period change: a scheduled change takes effect
                // exactly at the boundary, and the new period is simply billed
                // in full.
                //
                // Belt and braces today: phasesIn()'s overlap filter drops the
                // closed phase before this can see it, so relaxing the
                // comparison to `lessThan` changes no test. Kept because the
                // filter is about which phases are in the window and this is
                // about what a boundary means, and because the seat-change
                // packet will pair phases the filter does keep.
                continue;
            }

            if (! $current->prorates) {
                // The period this change happened in was not being invoiced —
                // a trial, a first payment still pending. Nothing was charged,
                // so there is nothing to credit. The flag was decided when the
                // change happened rather than read from the subscription's
                // state now, so a card failing next week cannot erase money
                // that was already earned.
                //
                // Which states count is an allow-list on SubscriptionState,
                // with a reason on each arm. past_due does prorate: its
                // document exists and is merely unpaid, and a failed card must
                // not also mean a free month on the dearer plan.
                continue;
            }

            if ($previous->planVersionId === $current->planVersionId
                && $previous->quantity === $current->quantity) {
                // Nothing changed. Two lines that cancel out today still carry
                // two different tax points, and after a rate change they stop
                // cancelling.
                //
                // The quantity half is live since the seat-only change
                // (v1.33.0): a phase on the same plan with other seats is a
                // change and prorates; only an identical pair is skipped.
                continue;
            }

            [$oldAmount, $oldBehavior] = $this->priceOf($previous, $subscription);
            [$newAmount, $newBehavior] = $this->priceOf($current, $subscription);

            $result = $this->calculator->planChange(
                period: $period,
                changeAt: $current->startedAt,
                oldAmount: $oldAmount,
                newAmount: $newAmount,
                timezone: $timezone,
                oldPlanVersionId: $previous->planVersionId,
                newPlanVersionId: $current->planVersionId,
                oldQuantity: $previous->quantity,
                newQuantity: $current->quantity,
                servedEnd: $servedEnd,
                oldBehavior: $oldBehavior,
                newBehavior: $newBehavior,
            );

            $lines = [...$lines, ...$result->lines];
        }

        return new ProrationResult($lines, $currency);
    }

    /**
     * What a phase costs for a whole period: the unit price times the seats —
     * the same `amount × quantity` the billing run puts on the document's
     * subscription line (`DatabaseBillingRun`, advance and arrears), so what
     * is credited is the prorated share of what was billed.
     *
     * HUMAN-QUEUE #172 (v1.34.1): a flat price is billed N-fold by that line
     * too, so a flat phase with several seats is consistent here and there;
     * what was wrong is that such a phase could be written at all. Every
     * writer now refuses it (`SeatQuantity`), and a legacy row keeps the
     * billing it has until the owner decides.
     *
     * Multiplied before the split, not after: ten seats prorated as one and
     * then multiplied would round once instead of once per whole, and the
     * customer would be a few forint out in one direction every time.
     */
    /**
     * @return array{0: Money, 1: TaxBehavior} the amount, and whether it already contains the tax (M7.4)
     */
    private function priceOf(SubscriptionPhaseRef $phase, SubscriptionRef $subscription): array
    {
        // At the country the PHASE was pinned to, not the subscription's
        // latest: each stretch is priced as it was sold (ADR 0008 6.).
        $price = $this->prices->resolve(
            $phase->planVersionId,
            $subscription->currency,
            $subscription->billingInterval,
            $subscription->intervalCount,
            $phase->priceCountry,
            $phase->fxPin,
        )->price;

        if (! $price->definition->model->isProratableByDay() || $price->amount === null) {
            // Asked of the model. The old test was whether a single amount
            // was stored, which only ever caught the tiered prices — a
            // metered or package price stores one too, and it is a unit
            // price. Splitting it by day credited a whole month's flat fee
            // against a charge of twenty-six forints.
            //
            // The `amount === null` half is unreachable: only a tiered price
            // stores nothing, and tiered is already refused by the model. It
            // stays because the two facts are independent — a future model
            // could store nothing and still claim to be periodic — and
            // because what it guards is a `times()` on null.
            throw new NotProratableByDay($phase->planVersionId, $price->definition->model);
        }

        return [$price->amount->times($phase->quantity), $price->taxBehavior];
    }
}
