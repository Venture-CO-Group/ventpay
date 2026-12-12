<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\ListPageExtras;
use App\Modules\Admin\Http\Controllers\Concerns\ShapesMerchantPayments;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Connect V6a: every merchant payment of the session's tenant and world, in
 * one list — `finance`, read-only, the U5 toolbar (saved views, CSV, drawer).
 */
final class MerchantPaymentsController
{
    use ShapesMerchantPayments;

    public function __invoke(ListQueryRequest $request, AdminScope $scope, MerchantPayments $payments, ListPageExtras $extras): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('MerchantPayments', ['tenant' => null, 'payments' => [], ...$extras->none()]);
        }

        $criteria = $request->criteria();
        $locale = MoneyDisplay::requestLocale();

        $page = $scope->forTenant($tenantId, fn () => $payments->page(cursor: $criteria->cursor, limit: $criteria->limit));

        return Inertia::render('MerchantPayments', [
            'tenant' => $tenantId,
            'payments' => array_map(fn ($p): array => $this->paymentRow($p, $locale), $page->payments),
            'nextCursor' => $page->nextCursor,
            ...$extras->for($criteria, $tenantId, $request->subject()),
        ]);
    }
}
