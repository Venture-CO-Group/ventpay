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
    public function __construct(private readonly Container $container) {}

    public function make(?string $driver = null): Invoicer
    {
        $driver ??= (string) Config::get('ventpay.invoicing.driver', 'null');

        LiveSwitch::guard($driver, 'ventpay.live.invoicing', 'INVOICING_LIVE');

        return match ($driver) {
            'null' => $this->container->make(NullInvoicer::class),
            'szamlazz' => $this->container->make(SzamlazzHuInvoicer::class),
            // The error says which of the two is missing: a switch that is off
            // and an adapter that does not exist are different problems.
            default => throw new RuntimeException("No invoicer adapter named '{$driver}' exists yet."),
        };
    }
}
