<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Merchant\Merchant;
use App\Modules\Payments\Domain\Merchant\MerchantContactChange;
use App\Modules\Payments\Domain\Merchant\MerchantDraft;
use App\Modules\Payments\Domain\Merchant\MerchantPage;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\Merchant\OnboardingComponent;
use App\Modules\Payments\Domain\Merchant\OnboardingSession;

/**
 * The bound tenant's merchants in the bound world (ADR 0012 1.).
 *
 * Every read and write is filtered by the caller's reference prefix, as
 * customers are (ADR 0012 14. (b)): a service client sees and touches only
 * merchants under its own prefix, and a foreign one is indistinguishable from
 * one that does not exist. In the live world every operation that reaches the
 * provider needs CONNECT_LIVE (`ConnectNotLive`).
 */
interface Merchants
{
    public function create(MerchantDraft $draft): Merchant;

    public function find(string $id): ?Merchant;

    public function page(?string $externalRef = null, ?MerchantStatus $status = null, ?string $cursor = null, int $limit = 50): MerchantPage;

    public function changeContact(string $id, MerchantContactChange $change, string $idempotencyKey): ?Merchant;

    /**
     * Embedded without `$returnUrl`; hosted on ventPay's own page with it
     * (V5a) — the caller has checked it against the tenant's return origins.
     * `$locale` is a supported language code, carried to the component.
     *
     * @param  list<OnboardingComponent>  $components
     */
    public function openOnboardingSession(string $id, array $components, string $idempotencyKey, ?string $returnUrl = null, ?string $locale = null): ?OnboardingSession;

    /**
     * Connect V3b (ADR 0012 11.): the merchant behind a connected account,
     * brought to what the provider says the account is now — the event that
     * triggered it is never read (4. tiltás). Runs in the bound tenant and
     * world, as the system.
     *
     * `$deauthorized`: the trigger was the provider's "the platform was
     * disconnected" event. Only then does an unreachable account mean
     * `disconnected` (final); otherwise ConnectedAccountUnreachable is thrown.
     * A transient provider failure is thrown as GatewayCallFailed either way.
     *
     * Returns false when no merchant in this tenant and world holds the account.
     */
    public function syncAccount(string $provider, string $accountReference, bool $deauthorized): bool;
}
