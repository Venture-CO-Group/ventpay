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
     * Normalised, and that is why it is not promoted: validating the argument
     * and then storing the raw string made CountryCode a validator in a value
     * object's clothes. A lowercase 'de' passed the check and then matched
     * nothing — not the member state list, not the evidence, which requires
     * upper case — so every such invoice went to review with a false reason,
     * blaming evidence that was perfectly fine.
     */
    public string $customerCountry;

    /**
     * @param  list<Evidence>  $evidence
     */
    public function __construct(
        string $customerCountry,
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
        /**
         * Whether anyone has confirmed this business customer's tax identity
         * for the country it is being billed to (specifikáció 11.3) — never
         * derived from the identity's own SHAPE, and never from a live VIES
         * check, which only ever answers for a community VAT number and
         * cannot speak to a non-Union identifier at all.
         *
         * Read by the engine only outside the Union, where it decides whether
         * an `isBusiness` customer skips the independent-evidence gate
         * (HUMAN-QUEUE #46, reopened, B1) or is held to the same one a
         * consumer is: a business identity nobody has confirmed is still only
         * the customer's own word, and a bare declaration does not buy a
         * business customer an exemption it would not also buy a consumer.
         * Defaults false — the safe reading for every caller that has not
         * been told otherwise, including every existing Tax test that built a
         * context before this flag existed.
         */
        public bool $businessIdentityVerified = false,
        // The name the buyer bills under, for the VIES name check (#75).
        public ?string $buyerName = null,
        /**
         * A read that must not leave the building — the next-invoice preview
         * (UI v2 U6). The engine then answers from a VIES check already on
         * file (`RemembersViesChecks`) and never asks the service; without one,
         * it states no treatment (`UndeterminableTax::viesNotChecked`). The
         * decision tree is the same one: only the source of the answer moves.
         */
        public bool $withoutNetwork = false,
        // The part of the document priced GROSS (tax-inclusive, M7.4), beside `amount`,
        // which stays the part priced net. Null = nothing is priced gross.
        public ?Money $grossAmount = null,
    ) {
        if ($grossAmount !== null && ! $grossAmount->currency->is($amount->currency)) {
            throw new InvalidArgumentException('The gross part is in a different currency than the net part.');
        }

        // Against the standard, not against a shape. A two-letter check passes
        // SP, UK and XI, none of which is a member state — so each one lands on
        // the outside-scope branch at zero per cent, with self-consistent
        // evidence and nothing to review.
        $this->customerCountry = CountryCode::parse($customerCountry)->value;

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

}
