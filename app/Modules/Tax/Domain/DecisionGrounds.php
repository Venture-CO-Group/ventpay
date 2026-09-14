<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * What established the customer's country.
 *
 * This exists because the recorder was inferring it. Its rule — a decided
 * determination naming a place of supply must have something behind it — is
 * right, but it could only recognise two of the three grounds the engine
 * actually uses, and the third, a domestic VAT number, has no evidence rows and
 * no verification row by design. So the engine produced decisions the recorder
 * threw out: a domestic business customer with no indications gathered, which
 * for a Hungarian SaaS is the ordinary case.
 *
 * Inference was the mistake, not the rule. The decision knows which ground it
 * stood on; it says so, and the recorder checks that the ground is actually
 * there rather than guessing which one to look for.
 */
enum DecisionGrounds: string
{
    /** Indications about the customer's location, of at least two kinds. */
    case Evidence = 'evidence';

    /** A VAT number the verification service confirmed, for this country. */
    case VerifiedVatNumber = 'verified_vat_number';

    /**
     * A VAT number of the home country, unverified.
     *
     * Not verified because nothing turns on it: the treatment is the home rate
     * either way, and inventing one is charged more rather than less. See
     * RuleTaxEngine::establishedByVatNumber for the assumption that rests on,
     * and tests/Contract/TaxHomeRateTest.php for where it is checked.
     */
    case DomesticVatNumber = 'domestic_vat_number';
}
