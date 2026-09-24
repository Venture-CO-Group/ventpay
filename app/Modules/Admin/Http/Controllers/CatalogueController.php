<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Catalog\Domain\Browse\PlanSummary;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The catalogue (specifikáció 20.1, 8): products and plans, with the version
 * a new subscription is sold on and the draft waiting behind it. Read only.
 * `finance` and above: prices and live coupon codes.
 */
final class CatalogueController
{
    public function __invoke(Request $request, AdminScope $scope, CatalogueBrowse $catalogue): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Catalogue', ['tenant' => null, 'plans' => []]);
        }

        $page = $scope->forTenant($tenantId, fn () => $catalogue->plans(
            cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
            limit: PageSize::from($request->query('limit')),
        ));

        return Inertia::render('Catalogue', [
            'tenant' => $tenantId,
            'plans' => array_map(fn (PlanSummary $p): array => self::summary($p), $page->plans),
            'nextCursor' => $page->nextCursor,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(PlanSummary $p): array
    {
        return [
            'id' => $p->id,
            'productKey' => $p->productKey,
            'productName' => $p->productName,
            'planKey' => $p->planKey,
            'name' => $p->name,
            'active' => $p->active,
            'currentVersion' => $p->currentVersion,
            'draftVersion' => $p->draftVersion,
        ];
    }
}
