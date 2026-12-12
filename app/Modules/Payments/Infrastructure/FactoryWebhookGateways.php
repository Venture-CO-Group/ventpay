<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectEventSource;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Webhooks\Domain\Contracts\WebhookGateways;
use RuntimeException;

/**
 * Payments' answer to "which adapter is this provider's?".
 *
 * It lives here because the factory does, and the factory is where the live
 * switch is checked — routing around it would be the ninth prohibition with a
 * webhook in front of it.
 *
 * The name must also match the driver this deployment is configured for. The
 * path segment says what the caller claims to be; the configuration says what
 * we are prepared to believe.
 */
final readonly class FactoryWebhookGateways implements WebhookGateways
{
    public function __construct(
        private GatewayFactory $factory,
        private GatewayProviders $providers,
    ) {}

    public function for(string $provider): PaymentGateway
    {
        // The configured driver, or a provider some tenant has an account
        // with (owner decision, 2026-11-01: a gateway per tenant). Never
        // merely a name off the URL.
        if (! $this->providers->acceptsEventsFrom($provider)) {
            // The name comes off a URL, and building the adapter from it would
            // mean a deployment running on the null driver starts processing
            // real provider events the moment a stale STRIPE_WEBHOOK_SECRET is
            // left in its environment. Which adapter answers is a
            // configuration question with a human gate in front of it; a path
            // segment is not that.
            throw new RuntimeException(
                "A webhook arrived for '{$provider}', which is neither this deployment's driver nor any tenant's gateway."
            );
        }

        return $this->factory->make($provider);
    }

    public function connectFor(string $provider): ConnectEventSource
    {
        if ($provider !== $this->providers->configured()) {
            throw new RuntimeException(
                "A Connect webhook arrived for '{$provider}', which is not this deployment's driver; merchants are on the platform's provider."
            );
        }

        $gateway = $this->factory->make($provider);

        if (! $gateway->capabilities()->supports('connect') || ! $gateway instanceof ConnectEventSource) {
            throw new RuntimeException("The '{$provider}' adapter has no Connect webhook.");
        }

        return $gateway;
    }
}
