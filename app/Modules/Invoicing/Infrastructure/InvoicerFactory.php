<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Platform\Domain\Tenancy\Mode;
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

    /**
     * The adapter one world issues through (ADR 0004 §9).
     *
     * LIVE: the configured driver, behind INVOICING_LIVE — `make()` as ever.
     * TEST: the Számlázz.hu test account when its own key is configured, the
     * NullInvoicer otherwise. Never the live driver: test documents on the
     * live account would be real invoices to the tax authority.
     */
    public function forMode(Mode $mode): Invoicer
    {
        return $mode->isLive()
            ? $this->make()
            : $this->container->make(self::ADAPTERS[self::driverFor($mode)]);
    }

    public static function driverFor(Mode $mode): string
    {
        if ($mode->isLive()) {
            return (string) Config::get('ventpay.invoicing.driver', 'null');
        }

        // A key of the environment, or one the owner stored for the active account (ADR 0014): either proves
        // the test world has an account of its own to issue on.
        return trim((string) Config::get('ventpay.invoicing.szamlazz.test_agent_key', '')) !== '' || app(InvoicerCredentialResolver::class)->holdsTestKey()
            ? 'szamlazz'
            : 'null';
    }
}
