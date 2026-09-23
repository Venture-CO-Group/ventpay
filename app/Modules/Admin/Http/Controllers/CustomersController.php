<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Customers\Domain\CustomerSummary;
use Illuminate\Http\Request;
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
    public function __invoke(Request $request, AdminScope $scope, CustomerBrowse $browse): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Customers', ['tenant' => null, 'customers' => []]);
        }

        $page = $scope->forTenant($tenantId, fn () => $browse->page(
            cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
            limit: PageSize::from($request->query('limit')),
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
        ]);
    }
}
