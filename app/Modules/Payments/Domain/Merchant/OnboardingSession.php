<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * An embedded onboarding session as `/v1` hands it out (ADR 0012 5., #149
 * A): one opaque `client_bootstrap` the SDK unpacks. The consuming backend
 * passes it on and neither logs nor stores it — it is a bearer credential for
 * the merchant's account. Null on a repeat with the same Idempotency-Key: the
 * secret is given once, and ventPay keeps no copy to give again.
 */
final readonly class OnboardingSession
{
    /**
     * @param  list<OnboardingComponent>  $components
     */
    public function __construct(
        public array $components,
        #[SensitiveParameter] public ?string $clientBootstrap,
        public Carbon $expiresAt,
    ) {}
}
