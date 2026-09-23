<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The billing document list (specifikáció 20.1, 5).
 *
 * `finance` AND ABOVE, set on the route: amounts, tax, fiscal numbers.
 *
 * EVERY AMOUNT LEAVES FORMATTED, as a string. The front end does not compute
 * money (CLAUDE.md §11) — not even the outstanding figure, which is
 * `total − credited` and is computed here, by `DocumentRef::outstanding()`,
 * in minor units.
 */
final class DocumentsController
{
    public function __invoke(
        Request $request,
        AdminScope $scope,
        BillingDocumentBrowse $documents,
        CustomerBrowse $customers,
    ): Response {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Documents', ['tenant' => null, 'documents' => []]);
        }

        $wanted = $request->query('status');
        $status = is_string($wanted) ? DocumentStatus::tryFrom($wanted) : null;

        [$page, $names] = $scope->forTenant($tenantId, function () use ($documents, $customers, $request, $status): array {
            $page = $documents->page(
                cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
                limit: PageSize::from($request->query('limit')),
                status: $status,
            );

            return [$page, $customers->namesOf(array_map(fn (DocumentRef $d): string => $d->customerId, $page->documents))];
        });

        return Inertia::render('Documents', [
            'tenant' => $tenantId,
            'status' => $status?->value,
            'documents' => array_map(fn (DocumentRef $document): array => [
                'id' => $document->id,
                'customerId' => $document->customerId,
                'customerName' => $names[$document->customerId] ?? null,
                'status' => $document->status->value,
                'periodStart' => $document->periodStart->toDateString(),
                'periodEnd' => $document->periodEnd->toDateString(),
                'finalizedAt' => $document->finalizedAt?->toDateString(),
                'total' => $document->total->formatted(),
                'outstanding' => $document->outstanding()->formatted(),
            ], $page->documents),
            'nextCursor' => $page->nextCursor,
        ]);
    }
}
