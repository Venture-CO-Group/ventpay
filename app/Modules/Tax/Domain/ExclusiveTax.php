<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use App\Modules\Platform\Domain\Money\Rounding;

/**
 * The tax ADDED on a net amount: `round(net × rate)`, basis points on integers,
 * ONE rounding (half up). The counterpart of `InclusiveTax`; the engine and the
 * screens that show a price's breakdown share it so they cannot differ.
 */
final class ExclusiveTax
{
    public static function on(int $netMinor, int $rateBps): int
    {
        return Rounding::halfUp($netMinor, $rateBps, 10_000);
    }
}
