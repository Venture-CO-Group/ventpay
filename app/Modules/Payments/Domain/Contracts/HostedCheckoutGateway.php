<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\CheckoutSessionRequest;
use App\Modules\Payments\Domain\Gateway\CheckoutSessionResult;
use App\Modules\Payments\Domain\Gateway\ConfirmedSetup;
use App\Modules\Payments\Domain\Gateway\GatewayCustomerRequest;

/**
 * A gateway that hosts the card form itself (the `hosted_checkout` capability).
 *
 * Apart from {@see PaymentGateway} on purpose: a provider without customers
 * or hosted pages implements nothing here instead of five methods that throw.
 * The capability is still declared in `capabilities()` and still asked —
 * the declaration is load-bearing, and an adapter that implements this
 * interface without declaring it is not used through it.
 *
 * Every write throws `GatewayCallFailed` when the provider refuses or cannot
 * be understood; every read returns null when the question could not be
 * answered. Never a guessed state.
 */
interface HostedCheckoutGateway
{
    /** The provider's id for the new customer. */
    public function createCustomer(GatewayCustomerRequest $request): string;

    public function createCheckoutSession(CheckoutSessionRequest $request): CheckoutSessionResult;

    public function findCheckoutSession(string $reference): ?CheckoutSessionResult;

    public function findSetup(string $reference): ?ConfirmedSetup;

    /**
     * The provider's own page where a customer replaces their card. The URL
     * only — handed to the caller, never stored.
     */
    public function createPortalSession(string $customerReference, string $returnUrl, string $idempotencyKey): string;
}
