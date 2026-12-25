<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use App\Modules\Platform\Domain\Money\Rounding;

/**
 * The tax inside a gross amount (ADR 0008 2., spec 6.3).
 *
 * `tax = round(gross × rate / (1 + rate))`, in basis points on integers — no
 * float anywhere — with ONE rounding (half up, away from zero for a credit, like
 * the platform's `Rounding`). The net is the gross MINUS this tax, a
 * subtraction, never a second rounding, so net + tax = gross bit for bit.
 *
 * The rate is an argument. It comes from the tax-rate table through the engine;
 * this class knows no rate.
 */
final class InclusiveTax
{
    public static function within(int $grossMinor, int $rateBps): int
    {
        return Rounding::halfUp($grossMinor, $rateBps, 10_000 + $rateBps);
    }
}
