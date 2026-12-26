<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\CardExpiry;
use App\Modules\Admin\Application\MoneyActionLimitView;
use App\Modules\Admin\Http\Requests\RefundPaymentRequest;
use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Billing\Domain\Documents\TokenPackageEvents;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Invoicing\Domain\Contracts\FiscalRecords;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentState;
use App\Modules\Invoicing\Domain\Invoicing\FiscalRecord;
use App\Modules\Ledger\Domain\Contracts\SourcedEntries;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\PaymentDetails;
use App\Modules\Payments\Domain\Gateway\FeeEvent;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\PaymentAttempt;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\RailStep;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Platform\Domain\Authorization\RoleRank;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Money;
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
        PaymentDetails $details,
        SourcedEntries $entries,
        FxRates $fxRates,
        FiscalRecords $fiscal,
        DisputeHolds $holds,
        MoneyActionLimitView $limitView,
        Tenants $tenants,
    ): Response {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $identity = $request->attributes->get('admin_identity');
        $locale = MoneyDisplay::requestLocale();

        $found = $scope->forTenant($tenantId, function () use ($payment, $payments, $customers, $details, $entries, $fxRates, $fiscal, $holds, $limitView, $tenants, $identity, $locale, $tenantId): ?array {
            $ref = $payments->detail($payment);

            if ($ref === null) {
                return null;
            }

            $outflow = $payments->outflows([$ref])[$ref->id];
            $refundable = $ref->amount->minus($outflow->refunded)->minus($outflow->refundsInFlight)->minus($outflow->withheld);
            $isOwner = $identity instanceof SsoIdentity && RoleRank::satisfies($identity->roles, 'owner');
            $held = $isOwner ? $holds->heldSubscriptionsForDocument($ref->billingDocumentId) : [];
            $disputes = $payments->disputes($ref->id);

            return [
                'ref' => $ref,
                'rail' => $details->rail($ref->id),
                'card' => $details->card($ref->id),
                'fees' => $this->fees($ref, $disputes, $tenantId, $entries),
                'fx' => $this->quotation($ref->billingDocumentId, $entries, $fxRates),
                'pdf' => $this->pdf($fiscal->forBillingDocument($ref->billingDocumentId)),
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
                'disputes' => $disputes,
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
            // The rail's steps, oldest first; the component maps `state` and
            // the screen translates `key`. `at` is null when unknown.
            'rail' => array_map(fn (RailStep $step): array => [
                'key' => $step->key,
                'state' => $step->state->value,
                'at' => $step->at?->toIso8601String(),
                // M7.12: the gateway's expected day, formatted here — the page
                // computes nothing. Null for every step but `paid_out`.
                'expectedOn' => $step->expectedOn?->copy()->locale($locale)->isoFormat('LL'),
            ], $found['rail']),
            // Brand, last four and the expiry the provider reported (D1) —
            // nothing that names the account at the provider.
            'card' => $found['card'] === null ? null : [
                'brand' => $found['card']->brand,
                'lastFour' => $found['card']->lastFour,
                'expiry' => CardExpiry::label($found['card']->expMonth, $found['card']->expYear),
                'detached' => $found['card']->detached,
            ],
            'fees' => $found['fees'],
            'fx' => $found['fx'],
            'pdf' => $found['pdf'],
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

    /**
     * The provider's fee and what is left of the payment, from what the
     * LEDGER booked — the screen cannot say a different number than the books
     * do. Null until a fee is booked.
     *
     * Net only when the fee is in the payment's own currency: subtracting
     * across currencies would be a conversion this page does not make.
     *
     * @param  list<DisputeRef>  $disputes
     * @return array{psp: ?string, net: ?string, dispute: ?string}|null
     */
    private function fees(PaymentRef $payment, array $disputes, string $tenantId, SourcedEntries $entries): ?array
    {
        $locale = MoneyDisplay::requestLocale();

        $fee = $entries->forSourceEvent(FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, $tenantId, $payment->id))?->total;

        $disputeFees = array_values(array_filter(array_map(
            fn (DisputeRef $d): ?Money => $entries->forSourceEvent(FeeEvent::idFor(FeeEvent::DISPUTE_FEE_CHARGED, $tenantId, $d->id))?->total,
            $disputes,
        )));

        if ($fee === null && $disputeFees === []) {
            return null;
        }

        $disputeTotal = null;

        foreach ($disputeFees as $one) {
            // One currency, or none: a sum across currencies is not a figure.
            if ($disputeTotal === null) {
                $disputeTotal = $one;
            } elseif ($disputeTotal->currency->code === $one->currency->code) {
                $disputeTotal = $disputeTotal->plus($one);
            } else {
                $disputeTotal = null;
                break;
            }
        }

        return [
            'psp' => $fee?->displayIn($locale),
            'net' => $fee !== null && $fee->currency->code === $payment->amount->currency->code
                ? $payment->amount->minus($fee)->displayIn($locale)
                : null,
            'dispute' => $disputeTotal?->displayIn($locale),
        ];
    }

    /**
     * The quotation the document's finalisation was converted at, from the
     * entry the ledger booked: rate, unit, source and date. Null for a
     * book-currency document (nothing was converted) and while the document
     * is not booked.
     *
     * @return array{currency: string, unit: int, rate: string, source: string, quoteDate: string}|null
     */
    private function quotation(string $documentId, SourcedEntries $entries, FxRates $fxRates): ?array
    {
        $entry = $entries->forSourceEvent(FinalizedEvent::idFor($documentId))
            ?? $entries->forSourceEvent(TokenPackageEvents::idFor('token_package.purchased', $documentId));

        if ($entry === null || $entry->fxRateId === null) {
            return null;
        }

        $rate = $fxRates->find($entry->fxRateId);

        if ($rate === null) {
            return null;
        }

        return [
            'currency' => $rate->currency,
            'unit' => $rate->unit,
            'rate' => $rate->rate,
            'source' => $rate->source,
            'quoteDate' => $entry->fxQuoteDate ?? $rate->quoteDate,
        ];
    }

    /**
     * The invoice's PDF as the screen can honestly describe it: the state of
     * the fiscal document the invoicer issued. A state, not a link — there is
     * no `/v1` PDF endpoint, and the admin does not serve the file.
     *
     * @param  list<FiscalRecord>  $records
     * @return array{status: string, number: ?string}
     */
    private function pdf(array $records): array
    {
        $invoices = array_values(array_filter($records, fn (FiscalRecord $r): bool => $r->kind === FiscalDocumentKind::Invoice));

        if ($invoices === []) {
            return ['status' => 'disabled', 'number' => null];
        }

        $latest = $invoices[count($invoices) - 1];

        return [
            'status' => match ($latest->state) {
                FiscalDocumentState::Issued => 'success',
                FiscalDocumentState::Pending => 'pending',
                FiscalDocumentState::Failed, FiscalDocumentState::Abandoned => 'error',
            },
            'number' => $latest->number,
        ];
    }
}
