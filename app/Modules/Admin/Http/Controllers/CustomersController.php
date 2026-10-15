<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\ListPageExtras;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Customers\Domain\CustomerSummary;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The customer list (specifikáció 20.1, 3).
 *
 * `support` AND ABOVE, set on the route: names and e-mail addresses are
 * personal data, and the `readonly` role exists for people who read revenue
 * figures, not for people who need to know who the customers are.
 *
 * FOUR FIELDS, and a test pins the list. The subscription list once shipped
 * an id no screen rendered; here anything new in the props has to pass that
 * test on purpose.
 */
final class CustomersController
{
    public function __invoke(ListQueryRequest $request, AdminScope $scope, CustomerBrowse $browse, ListPageExtras $extras): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Customers', ['tenant' => null, 'customers' => [], ...$extras->none()]);
        }

        $criteria = $request->criteria();

        $page = $scope->forTenant($tenantId, fn () => $browse->page(
            cursor: $criteria->cursor,
            limit: $criteria->limit,
            filter: $criteria->filter,
        ));

        return Inertia::render('Customers', [
            'tenant' => $tenantId,
            'customers' => array_map(fn (CustomerSummary $customer): array => [
                'id' => $customer->id,
                'name' => $customer->name,
                'email' => $customer->email,
                'createdAt' => $customer->createdAt->toDateString(),
            ], $page->customers),
            'nextCursor' => $page->nextCursor,
            ...$extras->for($criteria, $tenantId, $request->subject()),
        ]);
    }
}
