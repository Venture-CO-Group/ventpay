<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

/**
 * A card's expiry as the screens show it — `MM/YY` — or null when the
 * provider never reported one (UI v2 D1). Never a guess: an unknown expiry is
 * shown as unknown.
 */
final class CardExpiry
{
    public static function label(?int $month, ?int $year): ?string
    {
        if ($month === null || $year === null || $month < 1 || $month > 12 || $year < 1000 || $year > 9999) {
            return null;
        }

        return sprintf('%02d/%02d', $month, $year % 100);
    }
}
