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
     * The sweeper: a card detached here whose provider side did not answer
     * is detached again with the same key. One whose detach cannot be sent
     * at all is flagged for a person once (`attention`) and skipped after.
     *
     * @return array{detached: int, attention: int, failed: int}
     */
    public function sweep(): array;
}
