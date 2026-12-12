<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCheckoutStart;
use App\Modules\Payments\Domain\MerchantPayment\StartedMerchantCheckout;

/**
 * Guest payments on a merchant's own provider account through the hosted
 * page (Connect V4a, ADR 0012 2., 7.), on the bound tenant and world.
 */
interface MerchantCheckouts
{
    /**
     * The checks `start()` opens with — `CONNECT_LIVE` in the live world, a
     * visible merchant that can take payments — on their own, so a caller can
     * run them before it writes anything of its own (a new guest).
     */
    public function assertCanStart(string $merchantId): void;

    /**
     * Records the payment, opens the hosted checkout on the merchant's account
     * with a key derived from the payment's id
     * (`merchant-payment:<id>:checkout:<n>`, ADR 0012 12.), and hands back
     * ventPay's own redirect link. A failed provider call cancels the payment
     * and rethrows.
     *
     * The caller's own Idempotency-Key covers the whole call (`/v1`).
     */
    public function start(MerchantCheckoutStart $start): StartedMerchantCheckout;

    /**
     * A Connect event named this checkout on this account: the checkout is
     * read back from the merchant's account and the payment brought to it.
     * Resolved only through the checkout reference ventPay stored, held
     * against the stored account, the world and the amount (ADR 0012 14., B1).
     */
    public function settle(string $provider, string $accountReference, string $checkoutReference, bool $livemode): CheckoutSettlement;
}
