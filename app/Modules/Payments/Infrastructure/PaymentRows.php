<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * Payment, refund and dispute rows, read as refs — in ONE place.
 *
 * They were private to `DatabasePayments`, and the admin browse needed the
 * same mapping. The billing documents' `DocumentRows` exists for the same
 * reason: a second copy agrees with the first until a column is added to one.
 */
final readonly class PaymentRows
{
    public function __construct(private Currencies $currencies) {}

    public function disputeFrom(object $row): DisputeRef
    {
        return new DisputeRef(
            id: (string) $row->id,
            paymentId: (string) $row->payment_id,
            gatewayReference: (string) $row->gateway_reference,
            state: DisputeState::from((string) $row->state),
            amount: Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
            openedAt: Carbon::parse((string) $row->opened_at),
            // `tryFrom`, not `from`: a defensive read, not a trust in the
            // CHECK constraint alone — a row this class cannot explain reads
            // as `Other` rather than fatally erroring a payment screen.
            reason: $row->reason === null ? null : (DisputeReason::tryFrom((string) $row->reason) ?? DisputeReason::Other),
            respondBy: $row->respond_by === null ? null : Carbon::parse((string) $row->respond_by),
            resolvedAt: $row->resolved_at === null ? null : Carbon::parse((string) $row->resolved_at),
        );
    }

    public function paymentFrom(object $row): PaymentRef
    {
        return new PaymentRef(
            id: (string) $row->id,
            billingDocumentId: (string) $row->billing_document_id,
            customerId: (string) $row->customer_id,
            state: PaymentState::from((string) $row->state),
            amount: Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
            paymentMethodId: $row->payment_method_id === null ? null : (string) $row->payment_method_id,
            mandateId: $row->mandate_id === null ? null : (string) $row->mandate_id,
            gatewayReference: $row->gateway_reference === null ? null : (string) $row->gateway_reference,
            failureCode: $row->failure_code === null ? null : (string) $row->failure_code,
            settledAt: $row->settled_at === null ? null : Carbon::parse((string) $row->settled_at),
            // Nullable in the schema; a missing moment stays missing rather
            // than becoming today through `Carbon::parse('')`.
            createdAt: $row->created_at === null ? null : Carbon::parse((string) $row->created_at),
        );
    }

    public function refundFrom(object $row): RefundRef
    {
        return new RefundRef(
            id: (string) $row->id,
            paymentId: (string) $row->payment_id,
            amount: Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
            state: PaymentState::from((string) $row->state),
            reasonCode: (string) $row->reason_code,
            gatewayReference: $row->gateway_reference === null ? null : (string) $row->gateway_reference,
            failureCode: $row->failure_code === null ? null : (string) $row->failure_code,
            refundedAt: $row->refunded_at === null ? null : Carbon::parse((string) $row->refunded_at),
            reversedAt: ($row->reversed_at ?? null) === null ? null : Carbon::parse((string) $row->reversed_at),
        );
    }
}
