<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * Everything the decision needs, and nothing that would let it decide loosely.
 *
 * `suppliedOn` rather than "today": the rate that applies is the one in force
 * on the day of supply, and a document finalised in August for a July period
 * charges July's rate. Passing the current date here is the bug that makes a
 * rate change rewrite history.
 */
final readonly class TaxContext
{
    /**
     * @param  list<Evidence>  $evidence
     */
    public function __construct(
        public string $customerCountry,
        public bool $isBusiness,
        public ?string $vatNumber,
        public array $evidence,
        public Money $amount,
        public string $suppliedOn,
        /**
         * Which rate applies to what is being sold. Specifikáció 11.4 lists
         * four kinds and this system charges one of them today — but the
         * default is here rather than inside the engine, so that the day a
         * reduced-rate product exists, the caller states it and the engine has
         * nowhere to assume from. Assumed in the engine it would be a rate
         * chosen by the code, which is the prohibition this module is about.
         */
        public string $rateKind = 'standard',
    ) {
        if (preg_match('/^[A-Z]{2}$/', $customerCountry) !== 1) {
            throw new InvalidArgumentException("'{$customerCountry}' is not an ISO 3166-1 alpha-2 country code.");
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $suppliedOn) !== 1) {
            throw new InvalidArgumentException("'{$suppliedOn}' is not a Y-m-d date.");
        }

        if (! in_array($rateKind, ['standard', 'reduced', 'zero', 'exempt'], true)) {
            throw new InvalidArgumentException("'{$rateKind}' is not a tax rate kind (specifikáció 11.4).");
        }

        if ($vatNumber !== null && preg_match('/^[A-Za-z]{2}[\s0-9A-Za-z]{2,24}$/', $vatNumber) !== 1) {
            // Checked here so a malformed number becomes a refusal the caller
            // can act on, rather than an InvalidArgumentException leaving the
            // tax engine halfway through — which is a stopped billing run
            // instead of a document for review.
            throw new InvalidArgumentException("'{$vatNumber}' is not shaped like a community VAT number.");
        }
    }

    /**
     * The countries the evidence points at, each once.
     *
     * @return list<string>
     */
    public function evidenceCountries(): array
    {
        return array_values(array_unique(array_map(
            fn (Evidence $evidence): string => $evidence->country,
            $this->evidence,
        )));
    }
}
