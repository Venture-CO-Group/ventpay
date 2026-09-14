<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Webhooks\Domain\Contracts\WebhookGateways;

/**
 * Payments' answer to "which adapter is this provider's?".
 *
 * It lives here because the factory does, and the factory is where the live
 * switch is checked — routing around it would be the ninth prohibition with a
 * webhook in front of it.
 */
final readonly class FactoryWebhookGateways implements WebhookGateways
{
    public function __construct(private GatewayFactory $factory) {}

    public function for(string $provider): PaymentGateway
    {
        return $this->factory->make($provider);
    }
}
