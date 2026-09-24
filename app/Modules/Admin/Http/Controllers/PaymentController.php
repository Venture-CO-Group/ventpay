<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\PaymentAttempt;
use App\Modules\Payments\Domain\Payment\RefundRef;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One payment (specifikáció 20.1, 6): its attempts, refunds and disputes.
 *
 * No provider reference anywhere on this page — not the payment's, not a
 * refund's, not a dispute's — and no idempotency key. Every field is named.
 * 404 for anything that is not this tenant's payment.
 */
final class PaymentController
{
    public function __invoke(string $payment, AdminScope $scope, PaymentBrowse $payments, CustomerBrowse $customers): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $found = $scope->forTenant($tenantId, function () use ($payment, $payments, $customers): ?array {
            $ref = $payments->detail($payment);

            if ($ref === null) {
                return null;
            }

            return [
                'ref' => $ref,
                'name' => $customers->namesOf([$ref->customerId])[$ref->customerId] ?? null,
                'refunded' => $payments->refunded($ref),
                'attempts' => $payments->attempts($ref->id),
                'refunds' => $payments->refunds($ref->id),
                'disputes' => $payments->disputes($ref->id),
            ];
        });

        abort_if($found === null, 404);

        $ref = $found['ref'];

        return Inertia::render('Payment', [
            'tenant' => $tenantId,
            'payment' => [
                'id' => $ref->id,
                'billingDocumentId' => $ref->billingDocumentId,
                'customerId' => $ref->customerId,
                'customerName' => $found['name'],
                'state' => $ref->state->value,
                'amount' => $ref->amount->formatted(),
                // Succeeded refunds only: what actually went back.
                'refunded' => $found['refunded']->formatted(),
                'failureCode' => $ref->failureCode,
                'settledAt' => $ref->settledAt?->toDateString(),
                'createdAt' => $ref->createdAt?->toDateString(),
            ],
            'attempts' => array_map(fn (PaymentAttempt $a): array => [
                'ordinal' => $a->ordinal,
                'offSession' => $a->offSession,
                'state' => $a->state->value,
                'failureCode' => $a->failureCode,
                'attemptedAt' => $a->attemptedAt->toIso8601String(),
            ], $found['attempts']),
            'refunds' => array_map(fn (RefundRef $r): array => [
                'amount' => $r->amount->formatted(),
                'state' => $r->state->value,
                'reasonCode' => $r->reasonCode,
                'failureCode' => $r->failureCode,
                'refundedAt' => $r->refundedAt?->toDateString(),
            ], $found['refunds']),
            'disputes' => array_map(fn (DisputeRef $d): array => [
                'state' => $d->state->value,
                'amount' => $d->amount->formatted(),
                'reason' => $d->reason,
                'openedAt' => $d->openedAt->toDateString(),
                'respondBy' => $d->respondBy?->toDateString(),
                'resolvedAt' => $d->resolvedAt?->toDateString(),
            ], $found['disputes']),
        ]);
    }
}
