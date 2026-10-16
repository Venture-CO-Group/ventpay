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
    public const NO_RATE = 'no_rate';

    public const NO_RULE = 'no_rule';

    /** A read without the network (a preview) met a VAT number with no valid check on file. */
    public const VIES_NOT_CHECKED = 'vies_not_checked';

    /**
     * Which of the two it was, for a caller that has to say so somewhere other
     * than a log — the billing run parks the document for review with this as
     * the reason. Read from here, not parsed out of the message.
     */
    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function noRate(string $country, string $kind, string $onDate): self
    {
        return new self(
            "No {$kind} tax rate is on file for {$country} on {$onDate}. A rate is never assumed: an "
            .'invoice states a figure to a tax authority, and a guessed rate is a false statement. '
            .'Load the rate and re-run.',
            self::NO_RATE,
        );
    }

    public static function noRuleMatched(string $country): self
    {
        return new self(
            "The decision tree reached its end without a rule matching a customer in {$country}. "
            .'A default here would be a tax treatment chosen because nothing else fitted.',
            self::NO_RULE,
        );
    }

    public static function viesNotChecked(): self
    {
        return new self(
            'The VAT number has no valid check on file, and this read may not ask the service. '
            .'The treatment turns on the answer, so none is stated until the check is made.',
            self::VIES_NOT_CHECKED,
        );
    }
}
