<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * What the decision tree concluded (specifikáció 11.1).
 *
 * ManualReview is one of these rather than an exception, and that is the point
 * of the enum: "we could not decide" is an outcome a billing document has to be
 * able to carry, with its evidence attached, so a person can look at it. An
 * exception would leave the run with nothing to hand over.
 */
enum TaxTreatment: string
{
    /** The supplier's own country's rate. */
    case Domestic = 'domestic';

    /** Cross-border business customer with a confirmed VAT number: 0%. */
    case ReverseCharge = 'reverse_charge';

    /** The customer's member state's rate, declared through the one-stop shop. */
    case Oss = 'oss';

    /** Outside the Union: no EU VAT applies. */
    case OutsideScope = 'outside_scope';

    /** The evidence contradicts itself, or there is not enough of it. */
    case ManualReview = 'manual_review';

    /**
     * The wording a document carries. The specification names these for the
     * two zero-rated cases, where an invoice without the reference is not
     * merely untidy — it is missing the legal basis for charging nothing.
     */
    public function reference(): string
    {
        return match ($this) {
            self::Domestic => 'domestic vat',
            self::ReverseCharge => 'reverse charge',
            self::Oss => 'oss',
            self::OutsideScope => 'outside scope',
            self::ManualReview => 'manual review',
        };
    }

    public function isDecided(): bool
    {
        return $this !== self::ManualReview;
    }
}
