<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentFailureCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;

/**
 * The mirror of a merchant's guest money (ADR 0012 V2b), on the bound tenant
 * and world.
 *
 * A MIRROR: the money is on the merchant's own provider account, and these
 * rows follow the provider's read-back state (4th prohibition: never a
 * webhook payload's word). Nothing here reaches the ledger — the merchant's
 * takings are not Venture CO's revenue (ADR 0012 6.).
 *
 * In the live world every write needs CONNECT_LIVE (`ConnectNotLive`, 409),
 * at run time, here in the domain's implementation rather than in HTTP, so the
 * jobs and the reconciliation are covered too.
 */
interface MerchantPayments
{
    /**
     * @return string the new payment's id
     */
    public function record(MerchantPaymentDraft $draft): string;

    public function find(string $id): ?MerchantPaymentView;

    /**
     * A move on the payment's own machine. The refund states are not
     * targets: they follow from the refunds. Moving to the current state is
     * a no-op (a redelivered read-back).
     */
    public function moveTo(string $id, MerchantPaymentStatus $to, ?MerchantPaymentFailureCode $failure = null): void;

    /**
     * Idempotent on the provider reference: the same refund again returns the
     * same id; the same reference with other facts is refused.
     *
     * @return string the refund's id
     */
    public function recordRefund(string $paymentId, MerchantRefundDraft $draft): string;

    public function moveRefundTo(string $refundId, MerchantRefundStatus $to): void;

    /**
     * Records a dispute, or moves the one with this provider reference.
     *
     * @return string the dispute's id
     */
    public function recordDispute(string $paymentId, MerchantDisputeDraft $draft): string;
}
