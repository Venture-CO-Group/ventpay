<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\PeriodNotOnBoundary;
use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\PlanAllowList;
use App\Modules\Identity\Domain\PlanNotAllowed;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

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
        private readonly Catalogue $catalogue,
        private readonly ServiceClients $serviceClients,
        private readonly Customers $customers,
    ) {}

    public function preview(Request $request, string $subscription): JsonResponse
    {
        // Resolved ONCE per request (SHOULD #7 / comment fix, wizard packet
        // 1 review): `assertVisible()`'s own current-plan check and the
        // target-plan check below both need the caller's allow-list, and a
        // second `ServiceClients::find()` call for the same request answered
        // the same question twice.
        $allowList = $this->allowListForCaller($request);

        $this->assertVisible($allowList, $subscription);

        $validated = $request->validate([
            'plan_version_id' => ['required', 'uuid'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        $this->assertPlanAllowed($allowList, $validated['plan_version_id']);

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
        $allowList = $this->allowListForCaller($request);

        $this->assertVisible($allowList, $subscription);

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

        $this->assertPlanAllowed($allowList, $validated['plan_version_id']);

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

        // Read back from the phase that was just written, not computed before
        // it. The two would differ by a day if the change crossed midnight,
        // and by a whole plan if two changes raced — and what goes on the
        // invoice is what was recorded, so that is what the response has to
        // report.
        //
        // With the period the change was actually recorded in. Read back
        // without one, an advancePeriod() landing between the two calls would
        // make this answer about the next period — an empty line list, on a
        // response reporting a change that just cost money.
        try {
            $proration = $this->planner->forLastRecordedChange($subscription);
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
            $proration = $this->planner->forRecordedChange($subscription);
        }

        return response()->json(['data' => [
            'id' => $updated->id,
            'plan_version_id' => $updated->planVersionId,
            'state' => $updated->state->value,
            'current_period_end' => $updated->currentPeriodEnd->toIso8601String(),
            'proration' => $this->toArray($proration, $subscription),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(ProrationResult $result, string $subscriptionId): array
    {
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
            ], $result->lines),
            // The whole period's proration, not this change's price. A
            // second change in the same period adds two more lines and moves
            // this number, so a consumer that prints it as "we will deduct
            // this now" is wrong from the second change onwards. The name says
            // which of the two it is, because /v1 freezes.
            'period_net' => $result->net()->toArrayLocalized(MoneyDisplay::requestLocale()),
        ];
    }

    /**
     * Through the contract, not a query of another module's table: "no such
     * subscription in this tenant" is the answer the service already gives,
     * and row level security is what makes it true.
     *
     * B2 (wizard packet 1 review): a restricted service client whose
     * CURRENT plan — not the one it is asking to move onto — is outside its
     * allow-list gets the exact same 404 a foreign subscription gets. It
     * must not learn, through a different status code, that a subscription
     * exists on a plan it may not see: 403 would confirm that, a 404 does
     * not.
     *
     * S-b (security review, PR #97): a prefixed client WITHOUT an
     * allow-list still must not reach another app's customer's subscription
     * by id — `plan_allow_list` and `customer_ref_prefix` are independent
     * guards, and this endpoint takes a subscription id directly, never a
     * `customer_ref`, so `findByExternalRef()`'s own filter never runs for
     * it. `Customers::visibleToCaller()` is the id-based mirror that does.
     */
    /**
     * @param  list<string>|null  $allowList
     */
    private function assertVisible(?array $allowList, string $subscriptionId): void
    {
        if (! Str::isUuid($subscriptionId)) {
            // Before the query. Postgres rejects a malformed uuid with a
            // QueryException, which reaches the caller as a 500 and puts the
            // statement — bindings interpolated — into the log. "No such
            // subscription" is the honest answer, and it is the same one a
            // valid id belonging to another tenant gets, so the 404 says
            // nothing about what exists elsewhere.
            abort(404);
        }

        try {
            $subscription = $this->subscriptions->find($subscriptionId);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        if (! $this->customers->visibleToCaller($subscription->customerId)) {
            abort(404);
        }

        if (! $this->planAllowedById($allowList, $subscription->planVersionId)) {
            abort(404);
        }
    }

    /**
     * ADR 0003 §2 step 3: a service client with a configured plan
     * allow-list may not preview or apply a change onto a plan outside it —
     * checked before either does any work, so a refusal never follows a
     * written change.
     *
     * Throws `Identity\Domain\PlanNotAllowed` (SHOULD #7, wizard packet 1
     * review), rendered as a 403 problem by `ProblemRenderer` — no
     * `Problem` response is built here any more. This is the TARGET plan,
     * unlike `assertVisible()`'s current-plan check, and a 403 here is
     * right: the caller already knows the subscription exists (it just read
     * it), so refusing the move confirms nothing new.
     *
     * @param  list<string>|null  $allowList
     */
    private function assertPlanAllowed(?array $allowList, string $planVersionId): void
    {
        if (! $this->planAllowedById($allowList, $planVersionId)) {
            throw PlanNotAllowed::create();
        }
    }

    /**
     * `null` always passes — the caller holds no allow-list, which `preview()`
     * and `change()` resolve ONCE per request and share between the
     * current-plan and the target-plan check, rather than asking
     * `ServiceClients` the same question twice (comment fix, wizard packet 1
     * review).
     *
     * @param  list<string>|null  $allowList
     */
    private function planAllowedById(?array $allowList, string $planVersionId): bool
    {
        if ($allowList === null) {
            return true;
        }

        $planId = $this->catalogue->version($planVersionId)->planId;

        return PlanAllowList::allows($allowList, $planId);
    }

    /**
     * @return list<string>|null
     */
    private function allowListForCaller(Request $request): ?array
    {
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        if (! $identity instanceof ServiceIdentity) {
            return null;
        }

        return $this->serviceClients->find($identity->clientId)->planAllowList;
    }
}
