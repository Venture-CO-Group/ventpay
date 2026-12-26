<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

/**
 * Where a resolved price came from (ADR 0008 4.).
 */
enum PriceSource: string
{
    /** The country's own amount, on a price of the requested currency. */
    case Override = 'override';

    /** The catalogue's explicit price in the requested currency. */
    case Currency = 'currency';

    /**
     * Derived from the tenant's base currency by the MNB rate (specifikáció
     * 7.4), only for a tenant with `fx_fallback_enabled` and only when the plan
     * has no price in the requested currency. Pinned on the phase it opened.
     */
    case FxDerived = 'fx_derived';
}
