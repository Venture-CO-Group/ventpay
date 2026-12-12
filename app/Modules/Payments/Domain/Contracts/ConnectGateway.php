<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Gateway\AccountSessionResult;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUpdate;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutReadback;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutSession;

/**
 * The `connect` capability (ADR 0012 10.): merchants' own provider accounts,
 * charged by direct charge. Separate from `PaymentGateway` for the same reason
 * `HostedCheckoutGateway` is — an adapter that cannot do it does not pretend
 * to: it lacks the capability and `UnsupportedCapability` is thrown before
 * any of these is reached.
 *
 * V2a: the account and its onboarding session. The charge, refund and read-
 * back methods come with V4 (PLAN 4.).
 */
interface ConnectGateway
{
    public function createConnectedAccount(ConnectedAccountRequest $request): ConnectedAccountState;

    public function updateConnectedAccount(ConnectedAccountUpdate $update): ConnectedAccountState;

    public function retrieveConnectedAccount(string $reference): ConnectedAccountState;

    public function createAccountSession(AccountSessionRequest $request): AccountSessionResult;

    /**
     * A hosted checkout on the merchant's own account (direct charge, ADR 0012
     * 2., 7.; Connect V4a).
     */
    public function createMerchantCheckout(MerchantCheckoutRequest $request): MerchantCheckoutSession;

    /**
     * The checkout as the provider reports it now, read on the merchant's
     * account. Throws `GatewayCallFailed` when the provider cannot answer.
     */
    public function retrieveMerchantCheckout(string $accountReference, string $reference): MerchantCheckoutReadback;
}
