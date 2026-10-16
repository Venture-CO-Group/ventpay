<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Payment\PaymentCard;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\RailStep;

/**
 * What the payment and customer detail pages draw, beyond the list reads of
 * `PaymentBrowse` (UI v2 U6). Reads only, tenant-scoped by the connection.
 */
interface PaymentDetails
{
    /**
     * A customer's payments, newest first, at most `$limit` (bounded).
     *
     * @return list<PaymentRef>
     */
    public function forCustomer(string $customerId, int $limit = 50): array;

    /**
     * The money rail of one payment, oldest step first. Empty for an unknown
     * payment.
     *
     * Times come from the payment's own rows (attempts, settlement, refunds,
     * disputes) and, for the two moments no row keeps — the challenge and the
     * failure — from the recorded events while the outbox still holds them.
     *
     * @return list<RailStep>
     */
    public function rail(string $paymentId): array;

    /**
     * The card the payment was charged to, or null when it has none (an
     * unknown id, or a payment made without a stored method).
     */
    public function card(string $paymentId): ?PaymentCard;
}
