<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\ListPageExtras;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Merchant\Merchant;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Connect V6a: the merchants of the session's tenant, in the session's world
 * (the admin's world switch IS the livemode filter — RLS decides). `finance`
 * and above, read-only.
 *
 * NO PROVIDER NAME AND NO ACCOUNT ID (7th prohibition): the screen reads the
 * Domain's `Merchant`, which carries neither. Requirements go out as counts
 * here; the codes are on the merchant's page.
 */
final class MerchantsController
{
    public function __invoke(ListQueryRequest $request, AdminScope $scope, Merchants $merchants, ListPageExtras $extras): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Merchants', ['tenant' => null, 'merchants' => [], ...$extras->none()]);
        }

        $criteria = $request->criteria();

        $page = $scope->forTenant($tenantId, fn () => $merchants->page(
            status: MerchantStatus::tryFrom((string) $criteria->state),
            cursor: $criteria->cursor,
            limit: $criteria->limit,
        ));

        return Inertia::render('Merchants', [
            'tenant' => $tenantId,
            'merchants' => array_map(fn (Merchant $m): array => [
                'id' => $m->id,
                'externalRef' => $m->externalRef,
                'displayName' => $m->displayName,
                'status' => $m->status->value,
                'chargesEnabled' => $m->chargesEnabled,
                'payoutsEnabled' => $m->payoutsEnabled,
                'currentlyDue' => count($m->currentlyDue),
                'pastDue' => count($m->pastDue),
                'eventuallyDue' => count($m->eventuallyDue),
                'pendingVerification' => count($m->pendingVerification),
                'createdAt' => $m->createdAt->toDateString(),
            ], $page->merchants),
            'nextCursor' => $page->nextCursor,
            ...$extras->for($criteria, $tenantId, $request->subject()),
        ]);
    }
}
