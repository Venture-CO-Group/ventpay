<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Infrastructure\SimplePay\SimplePayGateway;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Which gateway the application gets.
 *
 * Two questions in order: is the live switch on, and does the adapter exist.
 * Asking them the other way round would let a missing adapter read as a
 * configuration problem, and a configuration problem as a missing adapter.
 */
final class GatewayFactory
{
    public function __construct(private readonly Container $container) {}

    public function make(?string $driver = null): PaymentGateway
    {
        $driver ??= (string) Config::get('ventpay.payments.driver', 'null');

        LiveSwitch::guard($driver, 'ventpay.live.payments', 'PAYMENTS_LIVE');

        return match ($driver) {
            'null' => $this->container->make(NullGateway::class),
            'stripe' => $this->container->make(StripeGateway::class),
            'simplepay' => $this->container->make(SimplePayGateway::class),
            // The error says which of the two is missing: a switch that is off
            // and an adapter that does not exist are different problems.
            default => throw new RuntimeException("No payment gateway adapter named '{$driver}' exists yet."),
        };
    }
}
