<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

/**
 * The embedded surfaces a session may open (ADR 0012 4.): onboarding, account
 * management, and the notification banner the provider requires when it is
 * the one collecting requirements.
 */
enum OnboardingComponent: string
{
    case Onboarding = 'onboarding';
    case Management = 'management';
    case Notifications = 'notifications';
}
