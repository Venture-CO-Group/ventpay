<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackageRef;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Token packages in the catalogue (M6.4b PR 7): what a customer buys tokens
 * in, with the tax rate KIND each product's packages are sold at — a single-
 * purpose voucher has one. Read only; packages are written through `/v1`.
 * `finance` and above, like the rest of the catalogue: prices.
 */
final class CatalogueTokenPackagesController
{
    public function __invoke(Request $request, AdminScope $scope, TokenPackages $packages): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('CatalogueTokenPackages', ['tenant' => null, 'packages' => []]);
        }

        $page = $scope->forTenant($tenantId, fn () => $packages->browse(
            is_string($request->query('cursor')) ? $request->query('cursor') : null,
            PageSize::from($request->query('limit')),
        ));

        $locale = MoneyDisplay::requestLocale();

        return Inertia::render('CatalogueTokenPackages', [
            'tenant' => $tenantId,
            'packages' => array_map(fn (TokenPackageRef $p): array => [
                'id' => $p->id,
                'productKey' => $p->productKey,
                'key' => $p->key,
                'name' => $p->name,
                'tokenCount' => $p->tokenCount,
                'expiresAfterDays' => $p->expiresAfterDays,
                'taxRateKind' => $p->taxRateKind,
                // Formatted here, localized (HUMAN-QUEUE #98): the frontend
                // does not compute or format money.
                'price' => $p->price->displayIn($locale),
                'published' => $p->isPublished(),
                'active' => $p->active,
            ], $page->packages),
            'nextCursor' => $page->nextCursor,
        ]);
    }
}
