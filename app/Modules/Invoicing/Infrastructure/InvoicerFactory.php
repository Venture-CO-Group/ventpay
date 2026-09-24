<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Exactly one invoicer per tenant (vezérelv 2.4). Which one is configuration;
 * whether it may be a live one is a human decision.
 */
final class InvoicerFactory
{
    /**
     * Every adapter by its driver name — the one list `make()` builds from and
     * the connectors screen checks a configured name against.
     */
    public const ADAPTERS = [
        'null' => NullInvoicer::class,
        'szamlazz' => SzamlazzHuInvoicer::class,
    ];

    public function __construct(private readonly Container $container) {}

    public function make(?string $driver = null): Invoicer
    {
        $driver ??= (string) Config::get('ventpay.invoicing.driver', 'null');

        LiveSwitch::guard($driver, 'ventpay.live.invoicing', 'INVOICING_LIVE');

        if (! array_key_exists($driver, self::ADAPTERS)) {
            // The error says which of the two is missing: a switch that is off
            // and an adapter that does not exist are different problems.
            throw new RuntimeException("No invoicer adapter named '{$driver}' exists yet.");
        }

        return $this->container->make(self::ADAPTERS[$driver]);
    }
}
