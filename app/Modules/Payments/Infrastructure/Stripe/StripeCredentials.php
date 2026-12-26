<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Infrastructure\GatewayCredentialResolver;
use App\Modules\Platform\Domain\Tenancy\Mode;

/**
 * The Stripe key one call goes out with (ADR 0014 6., 7.): the account's stored
 * key when it has one, the deployment's environment key otherwise — and either
 * way checked against the world on THIS call. Stripe's own concern.
 */
final class StripeCredentials
{
    public function __construct(private readonly GatewayCredentialResolver $resolver) {}

    /**
     * @throws \RuntimeException never naming the key; a CredentialUnavailable when a stored key cannot be used
     */
    public function secretFor(Mode $world): string
    {
        $stored = $this->resolver->stored('stripe');

        return $stored === null
            ? StripeKeyGuard::secretFor($world)
            : StripeKeyGuard::assertWorld($world, $stored->reveal());
    }
}
