<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentMethodPage;
use InvalidArgumentException;

/**
 * A guest's cards saved at a merchant (Connect V4b), on the bound tenant and
 * world. The caller has already checked that it may see the merchant and the
 * guest.
 */
interface MerchantPaymentMethods
{
    /**
     * The cards an off-session charge may use: not detached, the mandate in
     * force; oldest first, a page at a time.
     *
     * @throws InvalidArgumentException a cursor this API did not issue
     */
    public function forCustomer(string $merchantId, string $customerId, ?string $cursor = null, int $limit = 50): MerchantPaymentMethodPage;

    /**
     * Revokes the card's mandate and detaches it — here first, so nothing
     * charges it again, then at the provider with the card's own key. False
     * when no such card of this guest at this merchant exists.
     */
    public function detach(string $merchantId, string $customerId, string $paymentMethodId): bool;

    /**
     * A stolen card or a fraudulent charge (.claude/rules/payments.md): zero
     * retries and the card removed at once — the mandate revoked and the card
     * detached here in one transaction, then at the provider with the card's
     * own key (V4b review, B2).
     */
    public function revokeForFraud(string $paymentMethodId): void;

    /**
     * Offboarding (V6b): a merchant that can never charge again — rejected or
     * disconnected — keeps no card ventPay cloned onto its account. Every
     * attached or pending `platform`-scope card of the merchant has its mandate
     * revoked and is detached HERE, in the caller's transaction; at the provider
     * the sweeper detaches it — unless the account is no longer reachable
     * (`disconnected`), where there is nothing to call and the card is marked
     * detached there too. Returns how many it revoked.
     */
    public function revokePlatformCards(string $merchantId, bool $providerReachable): int;

    /**
     * A cloned platform card whose first guest-present charge did not succeed
     * (failed, canceled, expired, or abandoned) loses its mandate and is
     * detached — here at once, at the provider by the sweeper. Only a card whose
     * current mandate is still pending: a late failure never undoes a card that
     * was activated. Audited. Returns whether a card was revoked.
     */
    public function abandonPending(string $methodId, string $why): bool;

    /**
     * Cloned cards whose mandate stayed pending past the deadline
     * (`ventpay.connect.pending_clone_minutes`), or whose guest-present payment
     * ended without taking money, and that no payment is still in flight on.
     * Returns how many were abandoned.
     */
    public function sweepPending(): int;

    /**
     * The platform card these clones were made from is gone (the guest detached
     * it, or was forgotten): every merchant clone of it loses its mandate and is
     * detached. Audited. Returns how many.
     */
    public function revokeClonesOf(string $platformPaymentMethodId, string $by): int;

    /**
     * The sweeper: a card detached here whose provider side did not answer
     * is detached again with the same key. One whose detach cannot be sent
     * at all is flagged for a person once (`attention`) and skipped after.
     *
     * @return array{detached: int, attention: int, failed: int}
     */
    public function sweep(): array;
}
