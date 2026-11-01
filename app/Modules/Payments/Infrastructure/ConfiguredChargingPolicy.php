<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ChargingPolicy;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;

final class ConfiguredChargingPolicy implements ChargingPolicy
{
    public function __construct(
        private readonly Config $config,
        private readonly Application $app,
        private readonly GatewayProviders $providers,
    ) {}

    public function mayCharge(): bool
    {
        // The bound tenant's gateway (its active account, or the configured
        // driver): a tenant on a test-mode adapter may charge while another
        // tenant's gateway still waits for the live switch.
        $driver = $this->providers->active();

        // In production the Null driver never "charges": its success would
        // mark documents paid with no money behind them, live switch or not
        // (security review, PR #109). Tests keep using it as the stand-in
        // gateway under a live switch.
        if ($driver === 'null' && $this->app->environment('production')) {
            return false;
        }

        if ($this->config->get('ventpay.live.payments') === true) {
            return true;
        }

        $adapter = GatewayFactory::ADAPTERS[$driver] ?? null;

        return $adapter !== null
            && is_a($adapter, TestModeCapable::class, true)
            && $adapter::configuredForTestMode();
    }
}
