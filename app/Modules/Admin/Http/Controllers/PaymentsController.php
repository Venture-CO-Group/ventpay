<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use Illuminate\Http\Request;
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
    public function __invoke(Request $request, AdminScope $scope, PaymentBrowse $payments, CustomerBrowse $customers): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Payments', ['tenant' => null, 'payments' => []]);
        }

        $wanted = $request->query('state');
        $state = is_string($wanted) ? PaymentState::tryFrom($wanted) : null;

        [$page, $names] = $scope->forTenant($tenantId, function () use ($payments, $customers, $request, $state): array {
            $page = $payments->page(
                cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
                limit: PageSize::from($request->query('limit')),
                state: $state,
            );

            return [$page, $customers->namesOf(array_map(fn (PaymentRef $p): string => $p->customerId, $page->payments))];
        });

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
                'amount' => $payment->amount->formatted(),
                'failureCode' => $payment->failureCode,
                'settledAt' => $payment->settledAt?->toDateString(),
                'createdAt' => $payment->createdAt?->toDateString(),
            ], $page->payments),
            'nextCursor' => $page->nextCursor,
        ]);
    }
}
