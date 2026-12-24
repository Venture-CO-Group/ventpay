<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Contracts;

use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferView;

/**
 * The tenant's save-offer configuration (ADR 0009): a coupon of the
 * catalogue, for one plan or every plan (`planId` null), at most one active
 * per plan. Shared by both worlds, as the catalogue is. Audited.
 */
interface SaveOffers
{
    /** @return list<SaveOfferView> newest first */
    public function all(): array;

    /**
     * Activates a coupon as the offer for a plan (or every plan), replacing
     * the active one there. `InvalidArgumentException` for a coupon or plan
     * this tenant does not have.
     */
    public function create(string $couponId, ?string $planId): SaveOfferView;

    public function deactivate(string $saveOfferId): void;
}
