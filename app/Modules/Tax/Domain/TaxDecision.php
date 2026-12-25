<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * What was decided, and the grounds for it (specifikáció 11).
 *
 * The rate's id travels with the decision, not the percentage. A document that
 * stored "27%" and a rate table that later changed would still agree with each
 * other and both be unable to answer which row was applied; a document that
 * stores the row can be reconstructed years later, which is what a tax audit
 * asks for.
 *
 * A manual review carries no place of supply and no rate — deliberately. The
 * one thing a machine must not do here is pick the likelier of two
 * contradicting countries, and an object that could hold a "provisional" answer
 * is an object somebody will read as the answer.
 */
final readonly class TaxDecision
{
    /**
     * @param  list<Evidence>  $evidence  what the decision rested on, stored
     *                                    alongside it so the grounds survive
     */
    public function __construct(
        public TaxTreatment $treatment,
        public ?string $placeOfSupply,
        public ?string $taxRateId,
        public int $rateBps,
        public Money $taxAmount,
        public array $evidence,
        public ?string $viesCheckId = null,
        /**
         * Why a decision could not be taken. Null on anything decided.
         *
         * Kept because the engine works it out and would otherwise discard it:
         * "the indications disagree" and "there are not enough of them" need
         * different things done about them, and whoever works the review queue
         * should not have to re-derive which it was for every item.
         */
        public ?ReviewReason $reviewReason = null,
        /**
         * What established the place of supply. Null on a review and on a
         * treatment that names no place at all.
         */
        public ?DecisionGrounds $grounds = null,
        // The part of `taxAmount` that was extracted from a gross-priced amount
        // (M7.4); null when nothing was priced gross. The rest was added on a net.
        public ?Money $inclusiveTax = null,
    ) {
        // Only OSS, because only OSS can be reached under an outage: domestic
        // never asks the service, and the other treatments are not what the
        // fallback produces. Left open to every decided treatment, a `domestic`
        // row could carry the mark from a migration or a console script — and
        // HUMAN-QUEUE #44's "which invoices need revisiting" question rests on
        // that mark meaning exactly one thing.
        $noted = $reviewReason === ReviewReason::VerificationUnavailable && $treatment === TaxTreatment::Oss;

        if ($treatment === TaxTreatment::ManualReview && $reviewReason === null) {
            throw new InvalidArgumentException('A review has to say why.');
        }

        if ($treatment !== TaxTreatment::ManualReview && $reviewReason !== null && ! $noted) {
            // The same invariant the column carries, stated where a caller can
            // act on it. Left to the CHECK alone it arrives as a raw Postgres
            // message in the middle of a billing run, while every other
            // invariant here is a readable exception.
            throw new InvalidArgumentException(
                'The only note a decided determination may carry is an unreachable verification service, '
                .'and only on an OSS treatment — every other reason means the decision was not taken.'
            );
        }

        if ($placeOfSupply !== null && $grounds === null && $treatment->isDecided()) {
            throw new InvalidArgumentException(
                'A decision naming a place of supply has to say what established it.'
            );
        }
    }

    /**
     * The wording a document carries. The treatment's, and only the treatment's
     * — the review reason is for whoever works the queue, not for an invoice.
     */
    public function reference(): string
    {
        return $this->treatment->reference();
    }
}
