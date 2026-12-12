<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use App\Modules\Payments\Domain\Gateway\EmbeddedComponentSources;

/**
 * What ventPay's own onboarding page shows (V5a): the merchant's public
 * name, where it returns, in which language. `nonce` and `sources` only once
 * the single-use token has been spent on opening it.
 */
final readonly class HostedOnboardingPage
{
    /**
     * @param  list<OnboardingComponent>  $components
     */
    public function __construct(
        public string $merchantName,
        public string $returnUrl,
        public ?string $locale,
        public bool $livemode,
        public array $components,
        #[\SensitiveParameter] public ?string $nonce = null,
        public ?EmbeddedComponentSources $sources = null,
    ) {}
}
