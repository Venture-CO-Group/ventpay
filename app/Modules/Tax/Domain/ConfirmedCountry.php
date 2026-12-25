<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * Whether a set of evidence settles WHERE a customer is (specifikáció 11.2).
 *
 * The same bar the tax decision holds a consumer to: at least two pieces, and
 * none of them contradicting another. The price resolver asks it before it
 * lets a country change a price (ADR 0008 5.), so a customer cannot buy a
 * cheaper price by typing a different billing address — the address alone is
 * one piece, and a second one has to agree with it.
 *
 * Deliberately NOT "the most likely country": two pieces saying DE and one
 * saying HU is a contradiction, and a contradiction is `null`.
 */
final class ConfirmedCountry
{
    /**
     * @param  list<Evidence>  $evidence
     * @return string|null the ISO 3166-1 alpha-2 country, or null when nothing is confirmed
     */
    public static function of(array $evidence): ?string
    {
        if (count($evidence) < 2) {
            return null;
        }

        $countries = array_values(array_unique(array_map(
            static fn (Evidence $piece): string => $piece->country,
            $evidence,
        )));

        return count($countries) === 1 ? $countries[0] : null;
    }
}
