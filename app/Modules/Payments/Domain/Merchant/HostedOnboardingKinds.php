<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

/**
 * The two public-link route kinds of the hosted onboarding (V5a): the
 * single-use landing token in `hosted_url`, and the page's refresh nonce.
 */
final class HostedOnboardingKinds
{
    public const LANDING = 'merchant_onboarding';

    public const REFRESH = 'merchant_onboarding_refresh';
}
