<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\PlanAllowList;
use App\Modules\Identity\Domain\PlanNotAllowed;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PlanVersionController
{
    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly DatabaseManager $database,
        private readonly ServiceClients $serviceClients,
    ) {}

    public function store(Request $request, string $plan): JsonResponse
    {
        // Another tenant's plan is not found, not forbidden: 403 would confirm
        // that it exists.
        $this->assertVisible('plans', $plan);

        $version = $this->catalogue->draftVersion($plan);

        return response()->json(['data' => [
            'id' => $version->id,
            'plan_id' => $version->planId,
            'version' => $version->version,
            'published' => false,
        ]], 201);
    }

    public function show(Request $request, string $version): JsonResponse
    {
        $this->assertVisible('plan_versions', $version);

        $row = $this->database->connection()->table('plan_versions')->where('id', $version)->first();

        // ADR 0003 §2 step 3: a direct lookup, unlike the list, is refused
        // rather than filtered — there is nothing left to filter down to.
        if ($row !== null) {
            $this->assertPlanAllowed($request, (string) $row->plan_id);
        }

        $priceRows = $this->database->connection()->table('prices')
            ->where('plan_version_id', $version)
            ->orderBy('currency')
            ->get();

        // One query for every tier of the version, grouped here: a query per
        // price is a pattern that gets copied, and the next copy is on a list
        // endpoint.
        $tiersByPrice = $this->database->connection()->table('price_tiers')
            ->whereIn('price_id', $priceRows->pluck('id')->all())
            ->orderBy('tier_order')
            ->get()
            ->groupBy('price_id');

        $prices = $priceRows
            ->map(function (object $price) use ($tiersByPrice): array {
                $tiers = $tiersByPrice->get((string) $price->id, collect())
                    ->map(fn (object $tier): array => [
                        'up_to' => $tier->up_to === null ? null : (int) $tier->up_to,
                        'unit_amount_minor' => (int) $tier->unit_amount_minor,
                        'flat_amount_minor' => (int) $tier->flat_amount_minor,
                    ])->values()->all();

                return [
                    'id' => (string) $price->id,
                    'currency' => (string) $price->currency,
                    'interval' => (string) $price->billing_interval,
                    'interval_count' => (int) $price->interval_count,
                    'model' => (string) $price->model,
                    'tax_behavior' => (string) ($price->tax_behavior ?? 'exclusive'),
                    'amount_minor' => $price->amount_minor === null ? null : (int) $price->amount_minor,
                    'tiers' => $tiers,
                ];
            })->all();

        return response()->json(['data' => [
            'id' => (string) $row->id,
            'plan_id' => (string) $row->plan_id,
            'version' => (int) $row->version,
            'published' => $row->published_at !== null,
            'prices' => $prices,
            'features' => $this->catalogue->featuresFor($version),
        ]]);
    }

    public function setFeature(Request $request, string $version): JsonResponse
    {
        $this->assertVisible('plan_versions', $version);

        $validated = $request->validate([
            'feature_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
            // Null is unlimited; absent is not the same as null, so the field
            // is required and nullable rather than optional.
            'limit' => ['present', 'nullable', 'integer', 'min:0'],
        ]);

        $this->catalogue->setFeature($version, $validated['feature_key'], $validated['limit']);

        return response()->json(['data' => [
            'plan_version_id' => $version,
            'features' => $this->catalogue->featuresFor($version),
        ]]);
    }

    public function publish(string $version): JsonResponse
    {
        $this->assertVisible('plan_versions', $version);

        $published = $this->catalogue->publish($version);

        return response()->json(['data' => [
            'id' => $published->id,
            'plan_id' => $published->planId,
            'version' => $published->version,
            'published' => true,
            'published_at' => $published->publishedAt,
        ]]);
    }

    /**
     * Row level security already hides other tenants' rows, so "not visible"
     * and "does not exist" are the same query — and the same answer.
     */
    private function assertVisible(string $table, string $id): void
    {
        if (! $this->database->connection()->table($table)->where('id', $id)->exists()) {
            abort(404);
        }
    }

    /**
     * Always passes for anybody but a service client with a configured
     * allow-list (SHOULD #7, wizard packet 1 review): throws
     * `Identity\Domain\PlanNotAllowed`, rendered as a 403 problem by
     * `ProblemRenderer` through the `Forbidden` marker — no `Problem`
     * response is built here any more.
     *
     * By `$planId`, never a plan KEY (B1): the allow-list holds plan ids.
     */
    private function assertPlanAllowed(Request $request, string $planId): void
    {
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        if (! $identity instanceof ServiceIdentity) {
            return;
        }

        $allowList = $this->serviceClients->find($identity->clientId)->planAllowList;

        if (! PlanAllowList::allows($allowList, $planId)) {
            throw PlanNotAllowed::create();
        }
    }
}
