<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ChargingPolicy;
use Illuminate\Contracts\Config\Repository as Config;

final class ConfiguredChargingPolicy implements ChargingPolicy
{
    public function __construct(private readonly Config $config) {}

    public function mayCharge(): bool
    {
        if ($this->config->get('ventpay.live.payments') === true) {
            return true;
        }

        $adapter = GatewayFactory::ADAPTERS[(string) $this->config->get('ventpay.payments.driver', 'null')] ?? null;

        return $adapter !== null
            && is_a($adapter, TestModeCapable::class, true)
            && $adapter::configuredForTestMode();
    }
}
