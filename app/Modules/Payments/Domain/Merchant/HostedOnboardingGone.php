<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

use RuntimeException;

/**
 * A hosted onboarding link or its page that cannot be used any more — used,
 * expired, past its refresh budget, or returning to an origin no longer
 * allowed (V5a). The merchant starts again from the app: a new session.
 */
final class HostedOnboardingGone extends RuntimeException
{
    public static function make(): self
    {
        return new self('This onboarding link can no longer be used.');
    }
}
