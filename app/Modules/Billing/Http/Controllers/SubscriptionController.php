<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Http\Support\SubscriptionAccess;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationChannel;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationDraft;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationReason;
use App\Modules\Subscriptions\Domain\Contracts\CancellationFlow;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A subscription, read and ended through /v1 (Vemoa M3.4, 2026-10-23).
 *
 * The consumer app reads the subscription it started through
 * `/v1/checkout-sessions`, cancels it — at the period end unless it says
 * otherwise (spec 9.4) — and takes a boundary cancellation back before the
 * boundary. The lifecycle rules are the Subscriptions module's: this only
 * decides who may reach which subscription (`SubscriptionAccess`) and what
 * the answer looks like.
 *
 * NO FREE TEXT in the history. The reason the lifecycle records is a fixed
 * code-like string; a person's words have no business in an append-only event
 * history reached from a public API (the same rule `/change` follows with its
 * closed reason list). Since M7.5 (ADR 0009) the cancel takes the customer's
 * optional `reason_code` and `reason_text` additively: the code goes to the
 * cancellation request, the words to `reasons` (730 days) — never to the
 * history, the audit trail or a webhook.
 */
final class SubscriptionController
{
    /** What the event history records for a /v1 resume. */
    private const REASON = 'requested via /v1 by the consumer app';

    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly SubscriptionAccess $access,
        private readonly Customers $customers,
        private readonly CancellationFlow $flow,
    ) {}

    public function show(Request $request, string $subscription): JsonResponse
    {
        $ref = $this->access->visible($this->access->allowListFor($request), $subscription);

        return response()->json(['data' => $this->shape($ref)]);
    }

    public function cancel(Request $request, string $subscription): JsonResponse
    {
        $ref = $this->access->visible($this->access->allowListFor($request), $subscription);

        $validated = $request->validate([
            'at_period_end' => ['sometimes', 'boolean'],
            'reason_code' => ['sometimes', 'nullable', Rule::enum(CancellationReason::class)],
            'reason_text' => ['sometimes', 'nullable', 'string', 'max:'.CancellationDraft::TEXT_LIMIT],
        ]);

        // Defaults to the boundary (spec 9.4): the customer keeps what they
        // paid for, and only the renewal stops. Ending now is the exception,
        // asked for explicitly — and it credits nothing (`prorate_on_cancel`).
        // `boolean()`, not `=== false`: the rule above accepts 0, "0" and
        // "false" too, and each of them must mean "now", as the contract says.
        $immediately = ! $request->boolean('at_period_end', true);

        $updated = $this->flow->cancel($ref->id, $immediately, new CancellationDraft(
            CancellationChannel::Api,
            isset($validated['reason_code']) ? CancellationReason::from($validated['reason_code']) : null,
            $validated['reason_text'] ?? null,
        ));

        return response()->json(['data' => $this->shape($updated)]);
    }

    public function resume(Request $request, string $subscription): JsonResponse
    {
        $ref = $this->access->visible($this->access->allowListFor($request), $subscription);

        // Not ending: the state asked for is the state it is in. Answered
        // with the subscription rather than a refusal, so a retry under a
        // fresh key is as harmless as one under the same key. A terminal one
        // goes on to the lifecycle, which refuses it (409): a subscription
        // that has ended is not brought back by a resume (spec 9.4).
        if (! $ref->cancelAtPeriodEnd && ! $ref->state->isTerminal()) {
            return response()->json(['data' => $this->shape($ref)]);
        }

        $updated = $this->subscriptions->resume($ref->id, self::REASON);

        return response()->json(['data' => $this->shape($updated)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(SubscriptionRef $ref): array
    {
        return [
            'id' => $ref->id,
            // The consumer app's own reference, which is how it knows the
            // customer — never ventPay's customer id alone.
            'customer_ref' => $this->customers->externalRefOf($ref->customerId),
            'plan_version_id' => $ref->planVersionId,
            // Additive (v1.33.0): the seats the subscription holds.
            'quantity' => $this->subscriptions->quantityOf($ref->id),
            'state' => $ref->state->value,
            'currency' => $ref->currency,
            'interval' => $ref->billingInterval,
            'interval_count' => $ref->intervalCount,
            'current_period_start' => $ref->currentPeriodStart->toIso8601ZuluString(),
            'current_period_end' => $ref->currentPeriodEnd->toIso8601ZuluString(),
            'trial_end' => $ref->trialEnd?->toIso8601ZuluString(),
            'cancel_at_period_end' => $ref->cancelAtPeriodEnd,
            'canceled_at' => $ref->canceledAt?->toIso8601ZuluString(),
            'ended_at' => $ref->endedAt?->toIso8601ZuluString(),
        ];
    }
}
