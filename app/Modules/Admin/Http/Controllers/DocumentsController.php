<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\ListPageExtras;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The billing document list (specifikáció 20.1, 5).
 *
 * `finance` AND ABOVE, set on the route: amounts, tax, fiscal numbers.
 *
 * EVERY AMOUNT LEAVES FORMATTED, as a string. The front end does not compute
 * money (CLAUDE.md §11).
 *
 * "OWED" IS READ PER STATUS (`DocumentBalance`), and the first version was
 * not: it showed `total − credited` as outstanding on every row, so the
 * "Paid" filter listed every document at its full total, and a document
 * credited after payment showed a debt where a refund was due.
 */
final class DocumentsController
{
    public function __invoke(
        ListQueryRequest $request,
        AdminScope $scope,
        BillingDocumentBrowse $documents,
        CustomerBrowse $customers,
        ListPageExtras $extras,
    ): Response {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Documents', ['tenant' => null, 'documents' => [], ...$extras->none()]);
        }

        $criteria = $request->criteria();
        $status = DocumentStatus::tryFrom((string) $criteria->state);

        [$page, $names, $balances] = $scope->forTenant($tenantId, function () use ($documents, $customers, $criteria, $status): array {
            $page = $documents->page(
                cursor: $criteria->cursor,
                limit: $criteria->limit,
                status: $status,
                filter: $criteria->filter,
            );

            return [
                $page,
                $customers->namesOf(array_map(fn (DocumentRef $d): string => $d->customerId, $page->documents)),
                $documents->balances($page->documents),
            ];
        });

        $locale = MoneyDisplay::requestLocale();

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
                'total' => $document->total->displayIn($locale),
                'owed' => $balances[$document->id]->owed?->displayIn($locale),
                // WHY `owed` is null, said by the server: the page must not
                // guess from the status, or a future null-owed status would
                // silently read as "not a claim yet".
                'owedLabel' => match (true) {
                    $document->status === DocumentStatus::Draft => 'not_yet',
                    $document->status === DocumentStatus::Uncollectible => 'written_off',
                    default => null,
                },
                'creditedAfterPayment' => $balances[$document->id]->creditedAfterPayment?->displayIn($locale),
                // On the list too, not only in the detail: a written-off
                // document with tax still on the receivable is work for a person.
                'taxAwaitingReversal' => $balances[$document->id]->taxAwaitingReversal?->displayIn($locale),
            ], $page->documents),
            'nextCursor' => $page->nextCursor,
            ...$extras->for($criteria, $tenantId, $request->subject()),
        ]);
    }
}
