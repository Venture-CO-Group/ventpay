<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\ListPageExtras;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The payment list (specifikáció 20.1, 6), with the transaction money rail.
 *
 * `finance` and above. NAMED FIELDS, and a test pins them: a `PaymentRef`
 * carries the provider's own reference because the write side needs it, and
 * the seventh prohibition keeps it off every surface that is not a gateway
 * adapter. Nothing here passes a ref through whole.
 */
final class PaymentsController
{
    public function __invoke(ListQueryRequest $request, AdminScope $scope, PaymentBrowse $payments, CustomerBrowse $customers, ListPageExtras $extras): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Payments', ['tenant' => null, 'payments' => [], ...$extras->none()]);
        }

        $criteria = $request->criteria();
        $state = PaymentState::tryFrom((string) $criteria->state);

        [$page, $names, $outflows] = $scope->forTenant($tenantId, function () use ($payments, $customers, $criteria, $state): array {
            $page = $payments->page(
                cursor: $criteria->cursor,
                limit: $criteria->limit,
                state: $state,
                filter: $criteria->filter,
            );

            return [
                $page,
                $customers->namesOf(array_map(fn (PaymentRef $p): string => $p->customerId, $page->payments)),
                $payments->outflows($page->payments),
            ];
        });

        $locale = MoneyDisplay::requestLocale();

        return Inertia::render('Payments', [
            'tenant' => $tenantId,
            'state' => $state?->value,
            'payments' => array_map(fn (PaymentRef $payment): array => [
                'id' => $payment->id,
                'billingDocumentId' => $payment->billingDocumentId,
                'customerId' => $payment->customerId,
                'customerName' => $names[$payment->customerId] ?? null,
                // The rail reads this and nothing else.
                'state' => $payment->state->value,
                'amount' => $payment->amount->displayIn($locale),
                'failureCode' => $payment->failureCode,
                'settledAt' => $payment->settledAt?->toDateString(),
                'createdAt' => $payment->createdAt?->toDateString(),
                // A refund in flight or a dispute holding money: the rail shows
                // the payment's state, and this says its money is not all where
                // that state implies.
                'attention' => $outflows[$payment->id]->needsAttention(),
            ], $page->payments),
            'nextCursor' => $page->nextCursor,
            ...$extras->for($criteria, $tenantId, $request->subject()),
        ]);
    }
}
