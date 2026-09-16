<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use RuntimeException;

/**
 * The tax could not be determined, and no figure may be invented for it.
 *
 * Separate from a manual review, which is a decision *about* a document and
 * travels with it. This is the engine having nothing to say at all — most often
 * because no rate is on file for a country the tree says to charge. The
 * fourteen prohibitions forbid hardcoding a rate, and "the usual 27%" is
 * exactly the hardcoded rate that prohibition is about: an invoice states a
 * figure to a tax authority, and a guessed one is a false statement.
 */
final class UndeterminableTax extends RuntimeException
{
    public static function noRate(string $country, string $kind, string $onDate): self
    {
        return new self(
            "No {$kind} tax rate is on file for {$country} on {$onDate}. A rate is never assumed: an "
            .'invoice states a figure to a tax authority, and a guessed rate is a false statement. '
            .'Load the rate and re-run.'
        );
    }

    public static function noRuleMatched(string $country): self
    {
        return new self(
            "The decision tree reached its end without a rule matching a customer in {$country}. "
            .'A default here would be a tax treatment chosen because nothing else fitted.'
        );
    }
}
