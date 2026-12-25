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
     * Derived from the base currency by the MNB rate (specifikáció 7.4).
     * Reserved: nothing produces it until `fx_fallback_enabled` exists.
     */
    case FxDerived = 'fx_derived';
}
