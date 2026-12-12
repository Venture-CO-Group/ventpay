<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\MerchantCheckoutReadback;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentFailureCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPage;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Platform\Domain\Money\Money;

/**
 * The mirror of a merchant's guest money (ADR 0012 V2b), on the bound tenant
 * and world.
 *
 * A MIRROR: the money is on the merchant's own provider account, and these
 * rows follow the provider's read-back state (4th prohibition: never a
 * webhook payload's word). Nothing here reaches the ledger — the merchant's
 * takings are not Venture CO's revenue (ADR 0012 6.).
 *
 * Provider references come from the provider's answer or read-back ONLY —
 * never from a tenant, a `/v1` body or metadata (ADR 0012 11.); they are
 * unique across tenants, and a collision is `MerchantReferenceReused`.
 * `record()` itself is not idempotent: its caller (the V4 `/v1` path)
 * carries the Idempotency-Key.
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
     * A refund ventPay starts (`origin: api`): recorded pending and WITHOUT a
     * provider reference, before the provider is called, so its id can be the
     * provider idempotency key (`merchant-refund:<id>`, ADR 0012 12.) and the
     * ceiling is checked before the money moves.
     *
     * @return string the refund's id
     */
    public function openRefund(string $paymentId, Money $amount): string;

    /**
     * The provider's refund id, once it answered. The same one again is a
     * no-op; a different one is refused.
     */
    public function attachRefundReference(string $refundId, string $providerReference): void;

    /**
     * A refund as the provider reports it on read-back — one ventPay opened
     * (found by its attached reference) or one started out of band on the
     * provider's dashboard (`origin: provider`, ADR 0012 3.4 (b)).
     *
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

    /**
     * Stores the provider's checkout reference — from its answer only — with
     * the merchant account it was opened on, and claims it in the owner
     * register in the same transaction (V4a).
     */
    public function attachCheckout(string $id, string $checkoutReference, string $accountReference): void;

    /** The merchant account the payment's checkout was opened on. */
    public function accountOf(string $id): ?string;

    /** The payment behind a checkout, on the bound tenant and world. */
    public function findByCheckout(string $provider, string $checkoutReference): ?MerchantPaymentView;

    /** `find()`, narrowed to what the current caller may see (`/v1`). */
    public function findVisible(string $id): ?MerchantPaymentView;

    /**
     * The current caller's payments, oldest first, keyset-paged. A cursor
     * this API did not issue is an `InvalidArgumentException`.
     */
    public function page(?string $merchantId = null, ?string $externalRef = null, ?string $customerId = null, ?string $cursor = null, int $limit = 50): MerchantPaymentPage;

    /**
     * Brings the payment to the checkout as the provider READ BACK reports
     * it (never a payload): the state, the provider's references, the saved
     * card with its mandate (12.3), and the `merchant_payment.succeeded` /
     * `.failed` event. Repeating it changes nothing.
     */
    public function settleCheckout(string $id, MerchantCheckoutReadback $readback): void;
}
