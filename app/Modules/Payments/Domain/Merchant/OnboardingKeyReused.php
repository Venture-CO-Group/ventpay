<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

/**
 * The onboarding-session route stores nothing in the idempotency store (its
 * answer carries a secret), so the middleware cannot compare the request
 * bodies: this is that comparison, the middleware's own answer and type.
 */
final class OnboardingKeyReused extends RuntimeException implements Unprocessable
{
    public static function make(): self
    {
        return new self('This Idempotency-Key was used for a different request on this operation.');
    }

    public function problemType(): string
    {
        return 'idempotency-key-reused';
    }

    /**
     * @return array<string, scalar|null>
     */
    public function problemParameters(): array
    {
        return [];
    }
}
