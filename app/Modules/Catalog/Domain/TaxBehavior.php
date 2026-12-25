<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

/**
 * Whether a price already contains the tax (ADR 0008 1., spec 6.3).
 *
 * Exclusive is the platform's default and what every price was until M7.4: the
 * stated amount is the net and the tax is added on top. Inclusive means the
 * stated amount is what the customer pays, and the tax is extracted from it.
 * The tax RATE is never part of this: it comes from the tax-rate table.
 */
enum TaxBehavior: string
{
    case Exclusive = 'exclusive';
    case Inclusive = 'inclusive';

    public function isInclusive(): bool
    {
        return $this === self::Inclusive;
    }
}
