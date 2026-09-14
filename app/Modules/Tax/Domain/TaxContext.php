<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Facades\Config;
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

        /** @var array<string, string> $vatPrefixes */
        $vatPrefixes = Config::get('ventpay.tax.vat_prefix_countries', []);

        if (array_key_exists($customerCountry, $vatPrefixes)) {
            // A VAT prefix is not a country code, and the difference is worth a
            // refusal rather than a quiet correction. EL is the live case: it
            // passes the shape check above, it is not on the member state list,
            // and it therefore puts a Greek consumer's invoice on the
            // outside-scope branch at zero per cent with nothing to review.
            // Whoever passed it has an EL somewhere they think is a country,
            // and mapping it here would leave that source unfixed.
            throw new InvalidArgumentException(
                "'{$customerCountry}' is a VAT number prefix, not an ISO 3166-1 country code — "
                ."use '{$vatPrefixes[$customerCountry]}'."
            );
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $suppliedOn) !== 1) {
            throw new InvalidArgumentException("'{$suppliedOn}' is not a Y-m-d date.");
        }

        if (! in_array($rateKind, ['standard', 'reduced', 'zero', 'exempt'], true)) {
            throw new InvalidArgumentException("'{$rateKind}' is not a tax rate kind (specifikáció 11.4).");
        }

        if ($vatNumber !== null && ! VatNumber::looksValid($vatNumber)) {
            // Checked at the boundary, through the same type every other caller
            // uses. Written out separately here it disagreed with the adapters
            // — a number this accepted threw out of the null driver — and the
            // shape difference then arrived as a raw exception halfway through
            // the tax engine.
            //
            // This still throws, and deliberately: a malformed VAT number is
            // the caller's mistake and not a judgement call, so it belongs at
            // the edge where the caller can see it, not as a document for a
            // person to review. What changed is that it now happens BEFORE the
            // engine starts rather than in the middle of it.
            //
            // Without the number in the message: it identifies a sole trader
            // (HUMAN-QUEUE #47), and an exception message reaches a log.
            throw new InvalidArgumentException('The customer\'s VAT number is not shaped like one.');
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
