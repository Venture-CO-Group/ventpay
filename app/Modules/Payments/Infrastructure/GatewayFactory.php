<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Infrastructure\Elavon\ElavonGateway;
use App\Modules\Payments\Infrastructure\SimplePay\SimplePayGateway;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Contracts\Container\Container;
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
    /**
     * Every adapter by its driver name — the one list `make()` builds from and
     * the connectors screen checks a configured name against.
     */
    public const ADAPTERS = [
        'null' => NullGateway::class,
        'stripe' => StripeGateway::class,
        'simplepay' => SimplePayGateway::class,
        'elavon' => ElavonGateway::class,
    ];

    public function __construct(private readonly Container $container) {}


    /**
     * The adapter for a provider by name — or, without one, the bound
     * tenant's active gateway (`GatewayProviders::active()`): its activated
     * account's provider, or the configured driver.
     */
    public function make(?string $driver = null): PaymentGateway
    {
        $driver ??= $this->container->make(GatewayProviders::class)->active();

        // Test mode: an adapter whose credentials prove the provider's test
        // mode moves no real money, so it may run with the switch off. Every
        // other adapter, and the same adapter with live credentials, still
        // needs PAYMENTS_LIVE (and live credentials with the switch off do
        // not even boot — PaymentsServiceProvider).
        $adapter = self::ADAPTERS[$driver] ?? null;
        $testMode = $adapter !== null
            && is_a($adapter, TestModeCapable::class, true)
            && ($adapter::configuredForTestMode()
                // A test key the tenant stored itself (ADR 0014) proves the test world just as the environment's does.
                || $this->container->make(GatewayCredentialResolver::class)->holdsTestKey($driver));

        if (! $testMode) {
            LiveSwitch::guard($driver, 'ventpay.live.payments', 'PAYMENTS_LIVE');
        }

        if (! array_key_exists($driver, self::ADAPTERS)) {
            // The error says which of the two is missing: a switch that is off
            // and an adapter that does not exist are different problems.
            throw new RuntimeException("No payment gateway adapter named '{$driver}' exists yet.");
        }

        return $this->container->make(self::ADAPTERS[$driver]);
    }

    /**
     * Which provider an adapter instance speaks for — the inverse of
     * `ADAPTERS`. Null for anything that is not one of ours (a test double).
     */
    public static function nameOf(PaymentGateway $gateway): ?string
    {
        $name = array_search($gateway::class, self::ADAPTERS, true);

        return is_string($name) ? $name : null;
    }
}
