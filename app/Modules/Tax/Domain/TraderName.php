<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * Whether the name the VIES service holds for a VAT number is the buyer's
 * (HUMAN-QUEUE #75).
 *
 * Lenient on spelling, strict on identity: case, accents, punctuation and the
 * legal form ("Kft.", "GmbH", "Ltd") are not the name, and a service that
 * returns "BEISPIEL GMBH" for a buyer billing as "Beispiel GmbH." agrees.
 *
 * DIRECTIONAL (security review): every word the BUYER bills under must be in
 * the registered name — a billing name may shorten the company's, never add
 * to it. Symmetric containment let "Hans Müller" pass for "MÜLLER GMBH", the
 * very case #75 is about: a person quoting a company's valid number. And a
 * billing name that comes down to a single word must be the whole registered
 * name, or "Müller" would pass for every Müller company there is. Anything
 * else goes to a person — the cost of being wrong in the cheap direction.
 */
final class TraderName
{
    /** Legal forms and filler words that say what kind of company, not which. */
    private const NOISE = [
        'kft', 'bt', 'zrt', 'nyrt', 'kkt', 'ev', 'egyeni', 'vallalkozo', 'korlatolt', 'felelossegu', 'tarsasag',
        'gmbh', 'ag', 'kg', 'ohg', 'ug', 'ek', 'mbh', 'co', 'und', 'sa', 'sas', 'sarl', 'eurl', 'srl', 'spa', 'snc',
        'sl', 'slu', 'bv', 'nv', 'vof', 'ltd', 'limited', 'plc', 'llp', 'llc', 'inc', 'corp', 'oy', 'oyj', 'ab',
        'as', 'aps', 'asa', 'sro', 'spol', 'sp', 'zoo', 'z', 'o', 'oo', 'doo', 'ad', 'ood', 'eood', 'se', 'the', 'and',
    ];

    public static function matches(string $reported, string $billing): bool
    {
        $registered = self::words($reported);
        $billed = self::words($billing);

        if ($registered === [] || $billed === []) {
            return false;
        }

        if (array_diff($billed, $registered) !== []) {
            return false;
        }

        return count($billed) > 1 || count($registered) === 1;
    }

    /** @return list<string> */
    private static function words(string $name): array
    {
        $plain = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $name) ?: strtolower($name);
        $tokens = preg_split('/[^a-z0-9]+/', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_diff($tokens, self::NOISE)));
    }
}
