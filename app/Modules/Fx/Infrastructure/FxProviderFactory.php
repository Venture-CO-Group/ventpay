<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use RuntimeException;

final class FxProviderFactory
{
    public function __construct(private readonly Container $container) {}

    public function make(?string $driver = null): FxProvider
    {
        $driver ??= (string) Config::get('ventpay.fx.provider', 'null');

        LiveSwitch::guard($driver, 'ventpay.live.fx', 'FX_LIVE');

        return match ($driver) {
            'null' => $this->container->make(NullFxProvider::class),
            // The MNB adapter arrives in M3, together with the staleness rule.
            default => throw new RuntimeException("No FX provider named '{$driver}' exists yet."),
        };
    }
}
