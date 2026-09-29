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
     *
     * The non-breaking space is spelled as its own two RAW BYTES (`\xC2\xA0`,
     * its UTF-8 encoding), not `\x{00A0}` (PR #91 review S1, second round,
     * both reviewers): that Unicode escape needs the `/u` modifier to mean
     * anything, and `/u` is exactly what made `CLUSTER_SHAPE` — and through
     * it every caller, `SafeReason` included — go blind on a single invalid
     * UTF-8 byte anywhere in the WHOLE string: `preg_match_all()` with `/u`
     * returns `false`, not zero matches, on malformed input, and the old
     * code read `false` as "nothing here", leaving a real PAN sitting next
     * to a truncated database message or a mis-decoded header completely
     * unmasked. Byte-oriented (no `/u`) never validates UTF-8 at all, so it
     * cannot fail this way — the cost is that either raw byte alone (not
     * just the pair together) now reads as a separator, which only widens
     * what counts as "glued together", never what counts as a valid PAN.
     */
    private const CLUSTER_SEPARATORS = " \-.\xC2\xA0";

    /**
     * A MAXIMAL run of digits and the separators above — deliberately wider
     * than a single card number, on purpose: this is the span a greedy whole-
     * cluster Luhn check is tried against first, and the span `maskValid()`
     * falls back to windowing over token-by-token when that whole check
     * fails. One flat character class with a single trailing anchor digit —
     * no nested quantifier, so this stays linear in the input length: not
     * `ReDoS`-prone the way `(a+)+` is.
     *
     * No `/u` (PR #91 review S1, second round) — see `CLUSTER_SEPARATORS`.
     */
    private const CLUSTER_SHAPE = '/[0-9](?:[0-9'.self::CLUSTER_SEPARATORS.']*[0-9])?/';

    public static function isValid(string $candidate): bool
    {
        $digits = preg_replace('/[^0-9]/', '', $candidate);

        if ($digits === null) {
            // Fail closed (PR #91 review S1, second round): a regex engine
            // error must never read as "this is not a card number" — the
            // one caller that would make that mistake matter is `maskValid()`
            // below, and it never reaches this method without already having
            // decided the surrounding text is worth masking regardless.
            return true;
        }

        $length = strlen($digits);

        if ($length < 13 || $length > 19) {
            return false;
        }

        return self::passesLuhn($digits);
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
        $matched = preg_match_all(self::CLUSTER_SHAPE, $value, $clusters, PREG_OFFSET_CAPTURE);

        if ($matched === false) {
            // Fail closed (PR #91 review S1, second round): the engine
            // itself could not be trusted to answer, on THIS string, so
            // neither the separator-and-cluster logic below nor a Luhn check
            // gets to run on it either — every run of 13 or more digits,
            // unconditionally, is what stays safe when nothing else can be.
            return self::maskEveryLongDigitRun($value, $mask);
        }

        if ($matched === 0) {
            return $value;
        }

        $spans = [];

        foreach ($clusters[0] as [$cluster, $clusterOffset]) {
            if (self::isValid($cluster)) {
                $spans[] = [$clusterOffset, $clusterOffset + strlen($cluster)];

                continue;
            }

            $windows = self::validWindows($cluster, $clusterOffset);

            if ($windows === null) {
                return self::maskEveryLongDigitRun($value, $mask);
            }

            array_push($spans, ...$windows);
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
     * The fail-closed fallback (PR #91 review S1, second round): no
     * separator awareness, no Luhn check — either of those trusting a regex
     * engine that just failed on this exact string would be the same mistake
     * again. Every run of 13 or more digits, masked unconditionally.
     */
    private static function maskEveryLongDigitRun(string $value, string $mask): string
    {
        $masked = preg_replace('/[0-9]{13,}/', $mask, $value);

        // preg_replace failing on a pattern this simple — no alternation, no
        // backreference, nothing `/u` — would mean the engine itself is
        // unusable for this string; the only answer left that cannot leak a
        // PAN is not to return the string at all.
        return $masked ?? $mask;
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
     * @return ?list<array{int, int}> absolute [start, end) offsets in the
     *                                original string `maskValid()` was
     *                                given, or null on a regex engine
     *                                failure (PR #91 review S1, second
     *                                round) — `maskValid()` reads that as a
     *                                signal to fail the WHOLE call closed,
     *                                not just this one cluster.
     */
    private static function validWindows(string $cluster, int $clusterOffset): ?array
    {
        if (preg_match_all('/[0-9]+/', $cluster, $tokens, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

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
