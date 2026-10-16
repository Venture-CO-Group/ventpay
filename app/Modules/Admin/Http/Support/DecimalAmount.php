<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Support;

use App\Modules\Platform\Domain\Money\Currency;

/**
 * A decimal STRING typed in an admin form, turned into whole minor units.
 *
 * The browser sends text and never a number: "119.00" is parsed here, by
 * digits, with the currency's own exponent — no float ever holds it (first
 * prohibition). Anything that does not fit the exponent exactly is refused
 * rather than rounded: a price is not a place for a silent rounding.
 */
final class DecimalAmount
{
    /** 10^15 minor units: the same ceiling `/v1` puts on a price, so a frozen row can always be billed. */
    public const MAX_MINOR = 1_000_000_000_000_000;

    /**
     * @return int|null null when the text is not an amount of this currency
     */
    public static function toMinor(mixed $input, Currency $currency): ?int
    {
        if (! is_string($input) && ! is_int($input)) {
            return null;
        }

        $text = trim((string) $input);

        if (preg_match('/^(\d{1,16})(?:[.,](\d+))?$/', $text, $parts) !== 1) {
            return null;
        }

        $fraction = $parts[2] ?? '';

        if (strlen($fraction) > $currency->exponent) {
            return null;
        }

        $digits = $parts[1].str_pad($fraction, $currency->exponent, '0');
        $minor = (int) ltrim($digits, '0');

        return $minor > self::MAX_MINOR ? null : $minor;
    }

    /**
     * A percentage typed as "12.5" in basis points: 1250. Two decimals at most.
     */
    public static function toBasisPoints(mixed $input): ?int
    {
        if (! is_string($input) && ! is_int($input)) {
            return null;
        }

        if (preg_match('/^(\d{1,3})(?:[.,](\d{1,2}))?$/', trim((string) $input), $parts) !== 1) {
            return null;
        }

        $basisPoints = (int) ($parts[1].str_pad($parts[2] ?? '', 2, '0'));

        return $basisPoints > 10_000 ? null : $basisPoints;
    }
}
