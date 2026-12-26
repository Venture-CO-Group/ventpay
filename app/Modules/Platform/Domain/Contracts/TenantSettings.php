<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * The bound tenant's own settings. Every method acts on the BOUND tenant only —
 * row level security keeps another tenant's row out of reach.
 */
interface TenantSettings
{
    /**
     * `fx_fallback_enabled` (specifikáció 7.4): may a price in a currency the
     * plan does not list be derived from the base currency by the MNB rate.
     * False when the tenant never set it.
     */
    public function fxFallbackEnabled(): bool;

    public function setFxFallbackEnabled(bool $enabled): void;

    /**
     * The bound tenant's base currency (`tenants.default_currency`): the one its
     * catalogue is priced in, and the one an FX-derived price is converted from
     * (HUMAN-QUEUE #178 (e)).
     */
    public function baseCurrency(): string;
}
