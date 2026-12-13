<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\OffPlatformChargeView;

/**
 * Charges on a card ventPay cloned onto a merchant's account that ventPay did
 * not make — the merchant's own Dashboard, outside any mandate (Connect V6b,
 * HUMAN-QUEUE #169 (b), the owner's mitigation).
 *
 * An OBSERVATION, never money: no merchant-payment row, no ledger entry. The
 * charge is read back from the provider (4th prohibition: the event is a
 * trigger); a charge ventPay made is found by the references it stored and is
 * not an observation.
 */
interface MerchantOffPlatformCharges
{
    /**
     * A Connect event named this charge on this account and no ventPay payment
     * holds it. `Unknown`: not on a card ventPay cloned — the merchant's own
     * business, nothing read, nothing kept. `NotYet`: a ventPay charge on one
     * of the account's clones has no recorded outcome — this may be its intent.
     * `Mismatch`: the read-back is of another world or account.
     */
    public function observe(string $provider, string $accountReference, string $intentReference, bool $livemode): CheckoutSettlement;

    /**
     * A merchant's observations, newest first, in one query.
     *
     * @return list<OffPlatformChargeView>
     */
    public function forMerchant(string $merchantId, int $limit = 50): array;

    /** How many a merchant has: the admin's flag. */
    public function countFor(string $merchantId): int;
}
