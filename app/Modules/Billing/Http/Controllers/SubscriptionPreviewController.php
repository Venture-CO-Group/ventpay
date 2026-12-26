<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\PeriodNotOnBoundary;
use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Billing\Http\Support\SubscriptionAccess;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What a plan change would cost, and applying one.
 *
 * The preview and the change answer from the same planner, and the change
 * returns the figures it settled on — so a client can compare what it was
 * shown with what it got, and so can a test.
 */
final class SubscriptionPreviewController
{
    public function __construct(
        private readonly ProrationPlanner $planner,
        private readonly Subscriptions $subscriptions,
        private readonly SubscriptionAccess $access,
    ) {}

    public function preview(Request $request, string $subscription): JsonResponse
    {
        // Resolved ONCE per request (SHOULD #7 / comment fix, wizard packet
        // 1 review): `assertVisible()`'s own current-plan check and the
        // target-plan check below both need the caller's allow-list, and a
        // second `ServiceClients::find()` call for the same request answered
        // the same question twice.
        $allowList = $this->access->allowListFor($request);

        $current = $this->access->visible($allowList, $subscription);

        $validated = $request->validate([
            'plan_version_id' => ['required', 'uuid'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        $this->assertSeatCeiling($current->planVersionId, $validated);

        $this->access->assertPlanAllowed($allowList, $validated['plan_version_id']);

        return response()->json([
            'data' => $this->toArray(
                $this->planner->preview(
                    $subscription,
                    $validated['plan_version_id'],
                    isset($validated['quantity']) ? (int) $validated['quantity'] : null,
                ),
                $subscription,
            ),
        ]);
    }

    public function change(Request $request, string $subscription): JsonResponse
    {
        $allowList = $this->access->allowListFor($request);

        $current = $this->access->visible($allowList, $subscription);

        $validated = $request->validate([
            'plan_version_id' => ['required', 'uuid'],
            // A closed list, not free text. The reason reaches the
            // subscription's event history, which is append-only and kept for
            // years — and /v1 freezes, so a free-text field here is a
            // permanent channel for personal data into a table with no
            // deletion path. Anything in a person's own words goes in `note`,
            // which has its own retention rule.
            'reason' => ['required', Rule::enum(ChangeReason::class)->only(ChangeReason::clientChoosable())],
            'note' => ['sometimes', 'nullable', 'string', 'max:200'],
            // A ceiling: the quantity multiplies money, and an unbounded one
            // reaches the money arithmetic's own limit rather than a validation
            // message.
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        $this->assertSeatCeiling($current->planVersionId, $validated);

        $this->access->assertPlanAllowed($allowList, $validated['plan_version_id']);

        $updated = $this->subscriptions->changeNow(
            $subscription,
            $validated['plan_version_id'],
            ChangeReason::from($validated['reason']),
            // Null, not one. An omitted quantity means "the seats it has",
            // the same as on /preview — filling in 1 here cancelled nine of a
            // ten-seat subscription's licences and moved the proration by the
            // difference, on a request that said nothing about seats.
            isset($validated['quantity']) ? (int) $validated['quantity'] : null,
            $validated['note'] ?? null,
        );

        $proration = $this->readBack($subscription);

        return response()->json(['data' => [
            'id' => $updated->id,
            'plan_version_id' => $updated->planVersionId,
            'state' => $updated->state->value,
            'current_period_end' => $updated->currentPeriodEnd->toIso8601String(),
            'proration' => $this->toArray($proration, $subscription),
        ]]);
    }

    /**
     * `PATCH /v1/subscriptions/{id}` — the seats of a running subscription
     * (v1.33.0), the plan unchanged.
     *
     * The same changeNow() as `/change`, with the plan version the
     * subscription is already on and a fixed reason: what was proration for a
     * plan change is proration for seats, and the answer has the same shape —
     * plus the seats now held. Idempotency-Key is required by the route.
     */
    public function quantity(Request $request, string $subscription): JsonResponse
    {
        $allowList = $this->access->allowListFor($request);
        $current = $this->access->visible($allowList, $subscription);

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:'.max(1, (int) Config::get('ventpay.billing.max_seat_quantity', 10000))],
        ]);

        $quantity = (int) $validated['quantity'];

        if ($quantity === $this->subscriptions->quantityOf($subscription)) {
            return Problem::response(
                status: 422,
                type: 'quantity-unchanged',
                title: 'The subscription already has that many seats.',
                detail: 'The quantity equals the seats the subscription holds now; there is nothing to change.',
            );
        }

        $updated = $this->subscriptions->changeNow(
            $subscription,
            $current->planVersionId,
            ChangeReason::QuantityChange,
            $quantity,
        );

        return response()->json(['data' => [
            'id' => $updated->id,
            'plan_version_id' => $updated->planVersionId,
            'state' => $updated->state->value,
            'quantity' => $this->subscriptions->quantityOf($subscription),
            'current_period_end' => $updated->currentPeriodEnd->toIso8601String(),
            'proration' => $this->toArray($this->readBack($subscription), $subscription),
        ]]);
    }

    /**
     * The seat ceiling (`ventpay.billing.max_seat_quantity`) for a SEAT-ONLY
     * request — the same plan version, other seats — so it cannot be got round
     * through `/change` or `/preview`. A request onto another version keeps
     * the older, wider limit in the validators above: tightening it would
     * change `/v1`.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertSeatCeiling(string $currentPlanVersionId, array $validated): void
    {
        $ceiling = max(1, (int) Config::get('ventpay.billing.max_seat_quantity', 10000));

        if (($validated['plan_version_id'] ?? null) === $currentPlanVersionId
            && isset($validated['quantity'])
            && (int) $validated['quantity'] > $ceiling) {
            throw ValidationException::withMessages(['quantity' => 'The quantity is above the seat ceiling.']);
        }
    }

    /**
     * Read back from the phase that was just written, not computed before it.
     * The two would differ by a day if the change crossed midnight, and by a
     * whole plan if two changes raced — and what goes on the invoice is what
     * was recorded, so that is what the response has to report.
     *
     * With the period the change was actually recorded in. Read back without
     * one, an advancePeriod() landing between the two calls would make this
     * answer about the next period — an empty line list, on a response
     * reporting a change that just cost money.
     */
    private function readBack(string $subscription): ProrationResult
    {
        try {
            return $this->planner->forLastRecordedChange($subscription);
        } catch (PeriodNotOnBoundary) {
            // The change is committed. A failure reading it back must not come
            // out as a 4xx, because that says "your request was refused" about
            // something that happened.
            //
            // Defensive, and unreachable as things stand: a period rolling
            // under the request — even twice — still leaves the phase inside
            // a window the guard accepts, so no mutation of this arm fails a
            // test. Kept rather than tested, because what it protects is the
            // meaning of a status code on a path that has already written,
            // and the next caller of forLastRecordedChange() will not know
            // that.
            return $this->planner->forRecordedChange($subscription);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(ProrationResult $result, string $subscriptionId): array
    {
        // The TAX-FREE net, whatever the lines' price behaviour (M7.4).
        $figures = $this->planner->periodFigures($subscriptionId, $result);

        return [
            // Specifikáció 10.3: the discount is its own document line, not a
            // changed unit price, so these amounts are list price and the
            // billing run composes the two. Said out loud, because a consumer
            // app printing `period_net` as "what you will pay" is wrong by
            // exactly the discount whenever one is live.
            'amount_basis' => 'list_price_before_discounts',
            'discounts_apply' => $this->planner->discountsApply($subscriptionId),
            'lines' => array_map(fn ($line): array => [
                'kind' => $line->kind->value,
                // Minor units on the wire, always. A decimal string is a float
                // in the next language that parses it. `display` rides
                // beside it, additively (HUMAN-QUEUE #98) — the request's own
                // language, never a value a client parses back.
                'amount' => $line->amount->toArrayLocalized(MoneyDisplay::requestLocale()),
                // Remaining, not elapsed: this is the part of the period the
                // line is priced for. Named for what it is, because /v1 does
                // not get renamed later.
                'remaining_days' => $line->days,
                'prorated_at' => $line->proratedAt->toIso8601String(),
                // The day whose tax rate applies — different for the two
                // lines, and that difference is the point (spec 9.2).
                'tax_point_at' => $line->taxPointAt->toIso8601String(),
                'period_start' => $line->periodStart->toIso8601String(),
                'period_end' => $line->periodEnd->toIso8601String(),
                'quantity' => $line->quantity,
                'plan_version_id' => $line->planVersionId,
                // Additive (M7.4): `exclusive` — `amount` is the net, the tax is added; `inclusive` —
                // `amount` is the gross the customer pays, the tax is inside it (`period_net` has it taken out).
                'tax_behavior' => $line->taxBehavior->value,
            ], $result->lines),
            // The whole period's proration, not this change's price. A
            // second change in the same period adds two more lines and moves
            // this number, so a consumer that prints it as "we will deduct
            // this now" is wrong from the second change onwards. The name says
            // which of the two it is, because /v1 freezes.
            'period_net' => $figures->net->toArrayLocalized(MoneyDisplay::requestLocale()),
            // Additive (M7.4): false only when a gross line's tax cannot be decided yet (no billing
            // address); `period_net` is then the lines as listed.
            'period_net_determined' => $figures->netDetermined,
            // Additive (HUMAN-QUEUE #179 f): the GROSS the customer pays for the period — the document's
            // net plus all of its tax, from the same computation the billing run uses. `null` with
            // `period_total_determined: false` while the tax cannot be decided (no billing address, ...);
            // unlike `period_net_determined` this also covers net-priced lines, whose tax is just as open.
            'period_total' => $figures->total?->toArrayLocalized(MoneyDisplay::requestLocale()),
            'period_total_determined' => $figures->total !== null,
        ];
    }
}
