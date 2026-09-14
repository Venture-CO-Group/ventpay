<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use App\Modules\Platform\Domain\Money\Money;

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
    ) {}

    public function reference(): string
    {
        return $this->treatment->reference();
    }
}
