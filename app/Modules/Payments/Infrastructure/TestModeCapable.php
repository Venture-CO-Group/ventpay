<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

/**
 * An adapter whose provider has a test mode in which no real money moves.
 *
 * Such an adapter may be built with `PAYMENTS_LIVE=false` — but only while its
 * own credentials prove test mode — and it refuses to boot with credentials
 * that reach real money while the switch is off. The provider-specific rule
 * (which credential means what) stays inside the adapter.
 */
interface TestModeCapable
{
    /** True only when the configured credentials reach the provider's test mode. */
    public static function configuredForTestMode(): bool;

    /**
     * @throws \RuntimeException when live credentials are configured and $live is false
     */
    public static function assertBootable(bool $live): void;
}
