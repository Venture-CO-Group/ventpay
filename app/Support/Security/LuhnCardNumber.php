<?php

declare(strict_types=1);

namespace App\Support\Security;

/**
 * A card-number shape, PLUS the check digit card issuers actually compute
 * (HUMAN-QUEUE #96 (e)).
 *
 * `PayloadRedaction::PAN_SHAPE` already redacts a whole value that looks like
 * a card number — the right call there, because a field carrying nothing but
 * digits and separators in that range is either a PAN or something a false
 * positive can afford to over-redact. What neither `PayloadRedaction` nor
 * `SafeReason` could do until now is find a PAN sitting INSIDE a longer
 * string — a database error message, a provider's free-text decline reason —
 * without also masking an order number, a phone number or a migration
 * timestamp that merely happens to run 13-19 digits long. Luhn is the
 * difference: every network's real PAN passes it, and an arbitrary same-length
 * number passes only one time in ten.
 *
 * 13 to 19 digits: the second prohibition's own range — a card number is
 * never shorter or longer than that, across every network in
 * `scripts/secret-scan.sh`'s extended prefix list.
 */
final class LuhnCardNumber
{
    public const MASK = '[redacted]';

    /**
     * A digit run 13-19 long, each digit optionally followed by a single
     * space or dash — the same separator shape `PayloadRedaction::PAN_SHAPE`
     * anchors to a whole value, used here unanchored so it can match inside
     * a longer string.
     */
    private const EMBEDDED_SHAPE = '/(?<![0-9])(?:[0-9][ -]?){12,18}[0-9](?![0-9])/';

    public static function isValid(string $candidate): bool
    {
        $digits = preg_replace('/[^0-9]/', '', $candidate);
        $length = strlen((string) $digits);

        if ($length < 13 || $length > 19) {
            return false;
        }

        return self::passesLuhn((string) $digits);
    }

    /**
     * Every embedded, Luhn-valid candidate in the string, replaced with
     * `$mask`. A shape match that fails Luhn is left exactly as it was —
     * that is the false-positive control this class exists for.
     */
    public static function maskValid(string $value, string $mask = self::MASK): string
    {
        return (string) preg_replace_callback(
            self::EMBEDDED_SHAPE,
            fn (array $m): string => self::isValid($m[0]) ? $mask : $m[0],
            $value,
        );
    }

    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;

        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];

            if ($double) {
                $digit *= 2;

                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }
}
