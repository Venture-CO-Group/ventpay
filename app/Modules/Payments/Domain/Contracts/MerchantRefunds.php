<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundView;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeInterface;

/**
 * Refunds of merchant payments (Connect V4b, ADR 0012 2., 11.), on the bound
 * tenant and world.
 */
interface MerchantRefunds
{
    /**
     * A refund ventPay starts (`origin: api`): the row first, pending, then
     * the provider with the row's key (`merchant-refund:<id>`). No answer
     * leaves it pending for the sweeper; a refusal cancels it
     * (`MerchantRefundRefused`). `null` amount: what is left to refund.
     *
     * `requestKey` is the caller's `Idempotency-Key`, bound to the row: a
     * retry after a process died mid-call gets the same refund, never a
     * second payout (V4b review, B1).
     */
    public function refund(string $paymentId, ?Money $amount, ?MerchantRefundReason $reason, ?string $requestKey = null): MerchantRefundView;

    /**
     * A Connect event named a refund on this account: read back, and mirrored
     * if it gives back a charge of ours — `origin: provider` if ventPay did
     * not start it. `Unknown`: not on a charge of ours (the merchant's own
     * business, never imported).
     */
    public function syncRefund(string $provider, string $accountReference, string $refundReference, bool $livemode): CheckoutSettlement;

    /**
     * A Connect event named a charge of ours as refunded: every refund of it
     * is read back from the merchant's account and mirrored.
     */
    public function syncChargeRefunds(string $provider, string $accountReference, string $chargeReference, bool $livemode): CheckoutSettlement;

    /**
     * The sweeper (PLAN 5., V4): an opened refund with no provider reference
     * is replayed with its own key while the provider remembers it; after
     * that, the charge's refunds are read back and an unmatched one is
     * canceled — the provider's complete list says it never happened.
     *
     * @return array{replayed: int, canceled: int, failed: int}
     */
    public function sweep(): array;

    /**
     * The daily reconciliation (ADR 0012, risk 4): the refunds of every charge
     * of OURS created since `$since`, read back by the charge reference
     * ventPay stored — a refund the merchant gave on the provider's dashboard
     * whose event never came is mirrored (`origin: provider`). Only our
     * charges are asked about; the merchant's own sales never are.
     *
     * @return array{read: int, failed: int}
     */
    public function reconcile(DateTimeInterface $since): array;
}
