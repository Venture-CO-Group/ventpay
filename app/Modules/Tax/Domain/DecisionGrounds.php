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
     * The customer's own statement of where they are, and nothing else.
     *
     * Allowed domestically, where the answer does not turn on it — the home
     * rate applies either way (HUMAN-QUEUE #46, the owner's decision of
     * 2026-09-15) — and outside the Union for a BUSINESS customer, whose own
     * rules this ground does not touch.
     *
     * Outside the Union for a CONSUMER it is no longer reachable on a decided
     * determination: the owner's decision of 2026-10-01 (HUMAN-QUEUE #46,
     * reopened) requires at least one piece of evidence independent of the
     * customer's own statement before the engine decides at all, so a decided
     * outcome there always carries DecisionGrounds::Evidence instead.
     *
     * A separate ground rather than a missing one, and that is the point. A row
     * saying "evidence" with no evidence behind it is a lie; a row saying "the
     * customer told us" is the truth, and it is the truth an auditor would want
     * to be able to find.
     */
    case CustomerDeclaration = 'customer_declaration';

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
