<?php

declare(strict_types=1);

namespace App\Support\Drivers;

use Illuminate\Support\Facades\Config;

/**
 * The one place that decides whether a live adapter may be built.
 *
 * Each factory names its own switch, so the rule reads the same everywhere and
 * a new adapter cannot quietly invent a different one.
 */
final class LiveSwitch
{
    public static function guard(string $driver, string $configKey, string $envName): void
    {
        if ($driver === 'null') {
            return;
        }

        if (Config::get($configKey) !== true) {
            throw LiveDriverDisabled::for($driver, $envName);
        }
    }
}
