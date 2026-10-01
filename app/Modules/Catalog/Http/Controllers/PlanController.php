<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use App\Support\Http\CursorPage;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Plans: the admin surface of the catalogue.
 *
 * Reads are cursor-paginated, never offset — a plan added while someone walks
 * the list must not make a page repeat or skip.
 */
final class PlanController
{
    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly DatabaseManager $database,
        private readonly ServiceClients $serviceClients,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.CursorPage::MAX_LIMIT],
            'cursor' => ['sometimes', 'string'],
        ]);

        $query = $this->database->connection()->table('plans')->select(['id', 'product_id', 'key', 'name', 'active']);

        // ADR 0003 §2 step 3: a service client whose plan allow-list is not
        // null sees only the plans it may sell or read — filtered here, not
        // refused, because a list is still a legitimate answer with fewer
        // rows in it. `null` (unconfigured, and every client registered
        // before this existed) keeps today's behaviour.
        //
        // By `id`, never `key` (B1, wizard packet 1 review): a plan's key is
        // unique only per product, so filtering on it would open every
        // product's own plan of that key rather than the one the allow-list
        // actually names.
        $allowList = $this->planAllowListForCaller($request);

        if ($allowList !== null) {
            $query->whereIn('id', $allowList);
        }

        $page = CursorPage::from(
            $query,
            cursor: $validated['cursor'] ?? null,
            limit: (int) ($validated['limit'] ?? 50),
            column: 'key',
            tiebreak: 'id',
        );

        return response()->json([
            'data' => $page->items->map(fn (object $plan): array => [
                'id' => (string) $plan->id,
                'product_id' => (string) $plan->product_id,
                'key' => (string) $plan->key,
                'name' => (string) $plan->name,
                'active' => (bool) $plan->active,
            ])->all(),
            'meta' => ['next_cursor' => $page->nextCursor, 'limit' => $page->limit],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'plan_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:200'],
        ]);

        $plan = $this->catalogue->createPlan(
            $validated['product_key'],
            $validated['plan_key'],
            $validated['name'],
        );

        return response()->json(['data' => [
            'id' => $plan->id,
            'product_id' => $plan->productId,
            'key' => $plan->key,
            'name' => $plan->name,
        ]], 201);
    }

    /**
     * `null` for anybody but a service client with a configured list — a
     * person acts for the whole tenant, and the system is trusted the same
     * way `Authorization::require()` trusts it.
     *
     * @return list<string>|null
     */
    private function planAllowListForCaller(Request $request): ?array
    {
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        if (! $identity instanceof ServiceIdentity) {
            return null;
        }

        return $this->serviceClients->find($identity->clientId)->planAllowList;
    }
}
