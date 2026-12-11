<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Gateway\AccountSessionResult;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountRequest;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountState;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUpdate;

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
}
