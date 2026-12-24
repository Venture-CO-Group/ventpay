<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain\Contracts;

use App\Modules\Tax\Domain\StoredTaxRate;

interface TaxRates
{
    /**
     * The rate in force in a country on a day, or null.
     *
     * Null rather than a default: the caller has to decide what an absent rate
     * means, and for a document it means a refusal.
     *
     * @param  string  $country  ISO 3166-1 alpha-2, UPPER CASE. This is a
     *                           module boundary and the comparison is exact, so
     *                           'hu' finds nothing and the caller is sent to
     *                           the rate table to look for a row that is
     *                           already there. CountryCode is what produces the
     *                           canonical form.
     * @param  string  $kind  one of standard, reduced, zero, exempt — the
     *                        kind's uncoded row — or a rate code that
     *                        refines a kind (`reduced_5`, `reduced_18`,
     *                        v1.36.0), matched exactly: a code never falls
     *                        back to its kind, and a kind never to a code
     * @param  string  $onDate  the day of supply, Y-m-d — not today: a
     *                          document finalised in August for a July period
     *                          charges July's rate
     */
    public function inForce(string $country, string $kind, string $onDate): ?StoredTaxRate;
}
