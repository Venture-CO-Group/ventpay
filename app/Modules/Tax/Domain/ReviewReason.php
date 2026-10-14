<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * Why a decision could not be taken.
 *
 * A closed set, and a type rather than a string, because it was a free-form
 * phrase in the engine going into a fixed-width column — which means the
 * fifth reason somebody writes is what breaks a billing run, at the moment of
 * recording, after the decision. And because these are read by a person
 * working a queue: "they disagree" and "there are not enough of them" want
 * different things done about them, and "the tree" told that person nothing
 * at all.
 */
enum ReviewReason: string
{
    /** Indications point at different countries, or at one nobody claimed. */
    case ContradictingEvidence = 'contradicting_evidence';

    /** Not enough independent indications to establish the country. */
    case InsufficientEvidence = 'insufficient_evidence';

    /** The verification service could not be reached and nothing was cached. */
    case VerificationUnavailable = 'verification_unavailable';

    /** The decision tree itself concluded that a person should look. */
    case NoRule = 'no_rule';

    /**
     * The VAT number is valid, but the service names a different trader than
     * the buyer (#75): the number may be somebody else's.
     */
    case ViesNameMismatch = 'vies_name_mismatch';
}
