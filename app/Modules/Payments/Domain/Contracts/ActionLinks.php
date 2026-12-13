<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

/**
 * ventPay's own short-lived address for a customer challenge (HUMAN-QUEUE
 * #25/#90 (a)): what `payment.requires_action` carries instead of the
 * provider's, whose query string is a capability.
 */
interface ActionLinks
{
    /**
     * The public address that leads to `$providerUrl` until it expires — or,
     * `$singleUse`, until its first visit. `$lifetimeMinutes` replaces the configured
     * lifetime (a guest-present challenge lives as long as the pending card, V6b).
     */
    public function issue(string $paymentId, string $providerUrl, bool $singleUse = false, ?int $lifetimeMinutes = null): string;

    /**
     * The provider's address for a token: a string while the link lives,
     * `false` once it has expired, null when there never was one.
     */
    public function resolve(string $token): string|false|null;
}
