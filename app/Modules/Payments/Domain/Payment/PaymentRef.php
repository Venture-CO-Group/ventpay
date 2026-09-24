<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * A payment, as the rest of the system sees it.
 *
 * No provider fields: the gateway reference is here because reconciliation
 * needs to find the same object from either side (M2.4), and it is an opaque
 * string to everything above this module.
 */
final readonly class PaymentRef
{
    public function __construct(
        public string $id,
        public string $billingDocumentId,
        public string $customerId,
        public PaymentState $state,
        public Money $amount,
        public ?string $paymentMethodId = null,
        public ?string $mandateId = null,
        public ?string $gatewayReference = null,
        public ?string $failureCode = null,
        public ?Carbon $settledAt = null,
        /** When the payment was opened — for lists, which show newest last. */
        public ?Carbon $createdAt = null,
    ) {}
}
