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
     * Separator characters a card number is glued to a neighbouring digit
     * group with: an ordinary space, a dash, a dot, and the non-breaking
     * space a card issuer's own statement text sometimes carries (PR #91
     * review S1). Neither `CLUSTER_SHAPE` below nor `isValid()`'s own strip
     * cares which of these joins two digits — this class is not the shape
     * check, Luhn is what decides.
     */
    private const CLUSTER_SEPARATORS = " \-.\x{00A0}";

    /**
     * A MAXIMAL run of digits and the separators above — deliberately wider
     * than a single card number, on purpose: this is the span a greedy whole-
     * cluster Luhn check is tried against first, and the span `maskValid()`
     * falls back to windowing over token-by-token when that whole check
     * fails. One flat character class with a single trailing anchor digit —
     * no nested quantifier, so this stays linear in the input length: not
     * `ReDoS`-prone the way `(a+)+` is.
     */
    private const CLUSTER_SHAPE = '/[0-9](?:[0-9'.self::CLUSTER_SEPARATORS.']*[0-9])?/u';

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
     *
     * Each maximal digit-and-separator cluster is tried whole first — the
     * ordinary case, a single card number with nothing glued to it. Only
     * when that whole-cluster candidate fails Luhn (PR #91 review S1: it
     * fails whenever a PAN sits glued to a NEIGHBOURING digit group — an
     * expiry date, an order number, a trailing digit run — because those
     * extra digits change every digit the Luhn check weighs) does this fall
     * back to the separator-delimited tokens inside the cluster, trying
     * every contiguous run of them whose total length is still 13-19 digits.
     */
    public static function maskValid(string $value, string $mask = self::MASK): string
    {
        if (preg_match_all(self::CLUSTER_SHAPE, $value, $clusters, PREG_OFFSET_CAPTURE) === 0) {
            return $value;
        }

        $spans = [];

        foreach ($clusters[0] as [$cluster, $clusterOffset]) {
            if (self::isValid($cluster)) {
                $spans[] = [$clusterOffset, $clusterOffset + strlen($cluster)];

                continue;
            }

            array_push($spans, ...self::validWindows($cluster, $clusterOffset));
        }

        if ($spans === []) {
            return $value;
        }

        $masked = '';
        $cursor = 0;

        foreach ($spans as [$start, $end]) {
            $masked .= substr($value, $cursor, $start - $cursor).$mask;
            $cursor = $end;
        }

        return $masked.substr($value, $cursor);
    }

    /**
     * Every non-overlapping, Luhn-valid, 13-19-digit window made of
     * CONSECUTIVE separator-delimited tokens inside one cluster — the digit
     * groups a card number was glued to are still separate tokens, so a
     * window never has to span a token partially.
     *
     * Longest window at each starting token first: two digit groups plus a
     * short trailing number could coincidentally pass Luhn on a shorter
     * sub-window, and the longer, more complete grouping is the more
     * plausible card number to have matched by construction — the search
     * still falls back to shorter windows at the same start when the
     * longest one is not Luhn-valid.
     *
     * @return list<array{int, int}> absolute [start, end) offsets in the
     *                               original string `maskValid()` was given
     */
    private static function validWindows(string $cluster, int $clusterOffset): array
    {
        preg_match_all('/[0-9]+/', $cluster, $tokens, PREG_OFFSET_CAPTURE);

        /** @var list<array{string, int<0, max>}> $found */
        $found = $tokens[0];
        $count = count($found);
        $spans = [];
        $i = 0;

        while ($i < $count) {
            $ends = [];
            $length = 0;

            for ($j = $i; $j < $count; $j++) {
                $length += strlen($found[$j][0]);

                if ($length > 19) {
                    break;
                }

                if ($length >= 13) {
                    $ends[] = $j;
                }
            }

            $matchedAt = null;

            foreach (array_reverse($ends) as $j) {
                $digits = implode('', array_map(
                    fn (array $token): string => $token[0],
                    array_slice($found, $i, $j - $i + 1),
                ));

                if (self::passesLuhn($digits)) {
                    $matchedAt = $j;

                    break;
                }
            }

            if ($matchedAt === null) {
                $i++;

                continue;
            }

            /** @var int $start */
            $start = $found[$i][1];
            $lastToken = $found[$matchedAt];
            $end = $lastToken[1] + strlen($lastToken[0]);

            $spans[] = [$clusterOffset + $start, $clusterOffset + $end];
            $i = $matchedAt + 1;
        }

        return $spans;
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
