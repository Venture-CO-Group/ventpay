<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Oidc;

use App\Modules\Identity\Domain\SsoIdentity;

/**
 * A completed sign-in: who, with which roles, the billing details the person
 * agreed to share (if any), and the ID token kept only as the logout hint.
 */
final readonly class SignedIn
{
    public function __construct(
        public SsoIdentity $identity,
        public BillingProfile $billing,
        public string $idToken,
    ) {}
}
