<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Tax\Domain\Contracts\Vies;
use App\Support\Drivers\LiveSwitch;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use RuntimeException;

final class ViesFactory
{
    public function __construct(private readonly Container $container) {}

    public function make(?string $driver = null): Vies
    {
        $driver ??= (string) Config::get('ventpay.tax.vies_driver', 'null');

        // Behind the invoicing switch rather than a switch of its own: a
        // verification is only ever needed for a document that will be issued,
        // and a separate flag would be one more thing that can be on while the
        // thing it serves is off.
        LiveSwitch::guard($driver, 'ventpay.live.invoicing', 'INVOICING_LIVE');

        return match ($driver) {
            'null' => $this->container->make(NullVies::class),
            'eu' => $this->container->make(EuVies::class),
            default => throw new RuntimeException("No VAT verification driver named '{$driver}' exists yet."),
        };
    }
}
