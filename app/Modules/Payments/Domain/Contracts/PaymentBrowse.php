<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\PaymentAttempt;
use App\Modules\Payments\Domain\Payment\PaymentPage;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Platform\Domain\Money\Money;

/**
 * Payments for people who look at them — the admin list and detail.
 *
 * SEPARATE FROM `Payments`, which charges, retries, refunds and syncs with
 * the provider. That one throws for a payment it cannot find; a URL naming a
 * missing payment is ordinary and gets null here, which the screen answers
 * with a 404.
 *
 * The refs still carry the provider's references — the write side needs
 * them — and the SCREEN is what leaves them out. Every controller that
 * renders these names its fields.
 */
interface PaymentBrowse
{
    public function page(?string $cursor = null, int $limit = 25, ?PaymentState $state = null): PaymentPage;

    /** Null for anything that is not this tenant's payment, a non-id included. */
    public function detail(string $paymentId): ?PaymentRef;

    /**
     * The payments made against one billing document, oldest first.
     *
     * @return list<PaymentRef>
     */
    public function forDocument(string $billingDocumentId): array;

    /** @return list<PaymentAttempt> */
    public function attempts(string $paymentId): array;

    /** @return list<RefundRef> */
    public function refunds(string $paymentId): array;

    /** @return list<DisputeRef> */
    public function disputes(string $paymentId): array;

    /**
     * What has actually gone back to the customer: SUCCEEDED refunds only. A
     * pending or failed refund has not moved money, and counting it would
     * tell a finance reader a customer was paid back who was not.
     */
    public function refunded(PaymentRef $payment): Money;
}
