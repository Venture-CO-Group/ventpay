<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Merchant\HostedOnboardingGone;
use App\Modules\Payments\Domain\Merchant\HostedOnboardingPage;
use App\Modules\Platform\Domain\Problem\Conflict;

/**
 * ventPay's hosted onboarding page (Connect V5a; ADR 0012 4., 14. (c)). No
 * tenant is bound when these are called: the token or the nonce names it.
 *
 * - `landing` only reads: a link preview or a prefetch spends nothing.
 * - `start` spends the single-use token and issues the page's nonce.
 * - `refresh` trades the nonce for a fresh `client_bootstrap`, as often as
 *   the component asks, within the nonce's life and the refresh budget.
 *
 * Null: no such token or nonce. {@see HostedOnboardingGone}: used, expired or
 * no longer allowed. {@see Conflict}: the merchant is closed, or the world is
 * live without `CONNECT_LIVE`.
 */
interface HostedOnboardings
{
    public function landing(string $token): ?HostedOnboardingPage;

    public function start(string $token): ?HostedOnboardingPage;

    public function refresh(string $nonce): ?string;
}
