<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        private readonly DatabaseManager $database,
    ) {}

    public function preview(Request $request, string $subscription): JsonResponse
    {
        $this->assertVisible($subscription);

        $validated = $request->validate([
            'plan_version_id' => ['required', 'uuid'],
        ]);

        return response()->json([
            'data' => $this->toArray($this->planner->preview($subscription, $validated['plan_version_id'])),
        ]);
    }

    public function change(Request $request, string $subscription): JsonResponse
    {
        $this->assertVisible($subscription);

        $validated = $request->validate([
            'plan_version_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:200'],
            'quantity' => ['sometimes', 'integer', 'min:1'],
        ]);

        // The proration is computed before the change, from the state the
        // customer was shown; reading it afterwards would answer a different
        // question.
        $proration = $this->planner->preview($subscription, $validated['plan_version_id']);

        $updated = $this->subscriptions->changeNow(
            $subscription,
            $validated['plan_version_id'],
            $validated['reason'],
            (int) ($validated['quantity'] ?? 1),
        );

        return response()->json(['data' => [
            'id' => $updated->id,
            'plan_version_id' => $updated->planVersionId,
            'state' => $updated->state->value,
            'current_period_end' => $updated->currentPeriodEnd->toIso8601String(),
            'proration' => $this->toArray($proration),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(ProrationResult $result): array
    {
        return [
            'lines' => array_map(fn ($line): array => [
                'kind' => $line->kind->value,
                // Minor units on the wire, always. A decimal string is a float
                // in the next language that parses it.
                'amount' => $line->amount->toArray(),
                'days' => $line->days,
                'prorated_at' => $line->proratedAt->toIso8601String(),
                // The day whose tax rate applies — different for the two
                // lines, and that difference is the point (spec 9.2).
                'tax_point_at' => $line->taxPointAt->toIso8601String(),
                'plan_version_id' => $line->planVersionId,
            ], $result->lines),
            'net' => $result->net()->toArray(),
        ];
    }

    private function assertVisible(string $subscriptionId): void
    {
        // Row level security already hides other tenants' rows, so "not
        // visible" and "does not exist" are the same question — and the same
        // answer.
        if (! $this->database->connection()->table('subscriptions')->where('id', $subscriptionId)->exists()) {
            abort(404);
        }
    }
}
