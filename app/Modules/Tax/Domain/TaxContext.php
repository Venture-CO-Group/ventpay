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
    ) {
        if (preg_match('/^[A-Z]{2}$/', $customerCountry) !== 1) {
            throw new InvalidArgumentException("'{$customerCountry}' is not an ISO 3166-1 alpha-2 country code.");
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $suppliedOn) !== 1) {
            throw new InvalidArgumentException("'{$suppliedOn}' is not a Y-m-d date.");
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
