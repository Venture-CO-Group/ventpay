<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Catalog\Domain\Browse\CouponView;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Coupons (specifikáció 8.4). The discount leaves as text — "20%" or
 * "5.00 EUR" — because turning basis points into a percentage is arithmetic,
 * and the screen does none.
 */
final class CouponsController
{
    public function __invoke(Request $request, AdminScope $scope, CatalogueBrowse $catalogue): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Coupons', ['tenant' => null, 'coupons' => []]);
        }

        $page = $scope->forTenant($tenantId, fn () => $catalogue->coupons(
            cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
            limit: PageSize::from($request->query('limit')),
        ));

        $locale = MoneyDisplay::requestLocale();

        return Inertia::render('Coupons', [
            'tenant' => $tenantId,
            'coupons' => array_map(fn (CouponView $c): array => [
                'id' => $c->id,
                'code' => $c->code,
                // The percentage side is unaffected by #98 — only money is
                // localized, a basis-point percentage is the same number in
                // every language.
                'discount' => $c->percentage?->formatted() ?? $c->amount?->displayIn($locale),
                'duration' => $c->duration->value,
                'periods' => $c->durationInPeriods,
                'redeemBy' => $c->redeemBy?->toDateString(),
                'redeemed' => $c->timesRedeemed,
                'maxRedemptions' => $c->maxRedemptions,
                'stackable' => $c->stackable,
                'active' => $c->active,
                'planKey' => $c->planKey,
                'productKey' => $c->productKey,
            ], $page->coupons),
            'nextCursor' => $page->nextCursor,
        ]);
    }
}
