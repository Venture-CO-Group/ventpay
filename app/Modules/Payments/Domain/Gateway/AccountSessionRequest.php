<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\Merchant\OnboardingComponent;

/**
 * A short-lived session for the provider's embedded merchant surfaces.
 */
final readonly class AccountSessionRequest
{
    /**
     * @param  list<OnboardingComponent>  $components
     */
    public function __construct(
        public string $accountReference,
        public array $components,
        public string $idempotencyKey,
    ) {}
}
