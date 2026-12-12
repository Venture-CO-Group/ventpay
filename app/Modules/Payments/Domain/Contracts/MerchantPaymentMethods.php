<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentMethodView;

/**
 * A guest's cards saved at a merchant (Connect V4b), on the bound tenant and
 * world. The caller has already checked that it may see the merchant and the
 * guest.
 */
interface MerchantPaymentMethods
{
    /**
     * The cards an off-session charge may use: not detached, the mandate in
     * force.
     *
     * @return list<MerchantPaymentMethodView>
     */
    public function forCustomer(string $merchantId, string $customerId): array;

    /**
     * Revokes the card's mandate and detaches it — here first, so nothing
     * charges it again, then at the provider with the card's own key. False
     * when no such card of this guest at this merchant exists.
     */
    public function detach(string $merchantId, string $customerId, string $paymentMethodId): bool;
}
