<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\MoneyActionLimitView;
use App\Modules\Admin\Http\Requests\RefundPaymentRequest;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\PaymentAttempt;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Platform\Domain\Authorization\RoleRank;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Http\Request;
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
    public function __invoke(
        string $payment,
        Request $request,
        AdminScope $scope,
        PaymentBrowse $payments,
        CustomerBrowse $customers,
        DisputeHolds $holds,
        MoneyActionLimitView $limitView,
        Tenants $tenants,
    ): Response {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $identity = $request->attributes->get('admin_identity');
        $locale = MoneyDisplay::requestLocale();

        $found = $scope->forTenant($tenantId, function () use ($payment, $payments, $customers, $holds, $limitView, $tenants, $identity, $locale): ?array {
            $ref = $payments->detail($payment);

            if ($ref === null) {
                return null;
            }

            $outflow = $payments->outflows([$ref])[$ref->id];
            $refundable = $ref->amount->minus($outflow->refunded)->minus($outflow->refundsInFlight)->minus($outflow->withheld);
            $isOwner = $identity instanceof SsoIdentity && RoleRank::satisfies($identity->roles, 'owner');
            $held = $isOwner ? $holds->heldSubscriptionsForDocument($ref->billingDocumentId) : [];

            return [
                'ref' => $ref,
                'name' => $customers->namesOf([$ref->customerId])[$ref->customerId] ?? null,
                'outflow' => $outflow,
                // The refund dialog's affordance (UI v2 U9). A hint: the write
                // asks the Domain's ceiling and the limits again.
                'refund' => $identity instanceof SsoIdentity && $ref->state->isSettled() && $refundable->isPositive() && ! $tenants->isOffboarded()
                    ? [
                        'refundable' => $refundable->displayIn($locale),
                        'refundableMinor' => $refundable->amountMinor,
                        'currency' => $ref->amount->currency->code,
                        'reasonCodes' => RefundPaymentRequest::REASON_CODES,
                        'limits' => $limitView->for($identity->roles, $identity->subject, $locale),
                    ]
                    : null,
                // HUMAN-QUEUE #105 (b): owner only, and only while a hold is open.
                'restore' => $held === [] || $tenants->isOffboarded() ? null : ['subscriptionId' => $held[0]],
                'attempts' => $payments->attempts($ref->id),
                'refunds' => $payments->refunds($ref->id),
                'disputes' => $payments->disputes($ref->id),
            ];
        });

        abort_if($found === null, 404);

        $ref = $found['ref'];

        return Inertia::render('Payment', [
            'tenant' => $tenantId,
            'refund' => $found['refund'],
            'restore' => $found['restore'],
            'refundDone' => session('refunded'),
            'restoreDone' => session('restored'),
            'payment' => [
                'id' => $ref->id,
                'billingDocumentId' => $ref->billingDocumentId,
                'customerId' => $ref->customerId,
                'customerName' => $found['name'],
                'state' => $ref->state->value,
                'amount' => $ref->amount->displayIn($locale),
                // Three figures, not one: what went back, what may be going
                // back, and what a dispute holds. "Refunded" alone read a
                // payment with an unknown refund and a lost dispute as
                // untouched (`PaymentOutflow`).
                'refunded' => $found['outflow']->refunded->displayIn($locale),
                'refundsInFlight' => $found['outflow']->refundsInFlight->displayIn($locale),
                'withheld' => $found['outflow']->withheld->displayIn($locale),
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
                'amount' => $r->amount->displayIn($locale),
                'state' => $r->state->value,
                'reasonCode' => $r->reasonCode,
                'failureCode' => $r->failureCode,
                'refundedAt' => $r->refundedAt?->toDateString(),
                // Went out and came back: `failed` alone would read as "never
                // left", and here a new refund is owed (HUMAN-QUEUE #37).
                'reversedAt' => $r->reversedAt?->toDateString(),
            ], $found['refunds']),
            'disputes' => array_map(fn (DisputeRef $d): array => [
                'state' => $d->state->value,
                'amount' => $d->amount->displayIn($locale),
                // Whether this dispute's money is held right now. An early
                // inquiry holds nothing yet, a won dispute gave it back — the
                // same amount must not read the same in all three.
                'withheld' => $d->state->isWithheld(),
                // The DOMAIN reason, not the provider's own word (HUMAN-QUEUE
                // #92 a): `DisputeReason` closed that gap, the same way
                // `GatewayFailure` already closed it for a payment's decline
                // code — this now goes out because it has a domain meaning,
                // never the raw `disputes.reason` column value unmapped.
                'reason' => $d->reason?->value,
                'openedAt' => $d->openedAt->toDateString(),
                'respondBy' => $d->respondBy?->toDateString(),
                'resolvedAt' => $d->resolvedAt?->toDateString(),
            ], $found['disputes']),
        ]);
    }
}
