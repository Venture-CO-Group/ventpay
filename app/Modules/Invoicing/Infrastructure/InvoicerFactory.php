<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * Exactly one invoicer per tenant (vezérelv 2.4). Which one is configuration;
 * whether it may be a live one is a human decision.
 */
final class InvoicerFactory
{
    public function make(?string $driver = null): Invoicer
    {
        $driver ??= (string) Config::get('ventpay.invoicing.driver', 'null');

        LiveSwitch::guard($driver, 'ventpay.live.invoicing', 'INVOICING_LIVE');

        return match ($driver) {
            'null' => new NullInvoicer,
            // The Számlázz.hu Agent API adapter arrives in M3.
            default => throw new RuntimeException("No invoicer adapter named '{$driver}' exists yet."),
        };
    }
}
