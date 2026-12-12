<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;

/**
 * Disputes on merchant payments (Connect V4c, ADR 0012 2., 11., 13.; spec
 * 12.6). The dispute lives on the merchant's account; ventPay only mirrors it
 * — no ledger entry (ADR 0012 6.), and the evidence is the merchant's to give
 * on the provider's dashboard.
 */
interface MerchantDisputes
{
    /**
     * Reads the dispute back from the merchant's account and mirrors it on the
     * payment whose charge ventPay itself stored (B1): `Unknown` for a dispute
     * on anyone else's charge (the merchant's own traffic), `Mismatch` when
     * the read-back's account, world, currency or amount cannot be the
     * payment's.
     */
    public function sync(string $provider, string $accountReference, string $disputeReference, bool $livemode): CheckoutSettlement;
}
