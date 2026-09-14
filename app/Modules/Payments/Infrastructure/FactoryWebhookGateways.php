<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Webhooks\Domain\Contracts\WebhookGateways;
use Illuminate\Support\Facades\Config;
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
    public function __construct(private GatewayFactory $factory) {}

    public function for(string $provider): PaymentGateway
    {
        $configured = (string) Config::get('ventpay.payments.driver');

        if ($provider !== $configured) {
            // The name comes off a URL, and building the adapter from it would
            // mean a deployment running on the null driver starts processing
            // real provider events the moment a stale STRIPE_WEBHOOK_SECRET is
            // left in its environment. Which adapter answers is a
            // configuration question with a human gate in front of it; a path
            // segment is not that.
            throw new RuntimeException(
                "A webhook arrived for '{$provider}' while this deployment runs on '{$configured}'."
            );
        }

        return $this->factory->make($provider);
    }
}
