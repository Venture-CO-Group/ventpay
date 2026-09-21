<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * A determination as another module may read it back.
 *
 * Deliberately not `TaxDecision`: that carries the evidence a decision rested
 * on — addresses, IP countries, VIES answers — and nothing outside Tax has
 * any business with those. What a fiscal document needs is three facts: how
 * the supply is treated, at what rate, and the legal basis to print when the
 * rate is zero.
 *
 * Read-only by construction. The eleventh prohibition is about not hardcoding
 * a rate; this is the opposite direction, and the same principle — the rate
 * comes from where it was decided, not from arithmetic on the amounts.
 */
final readonly class RecordedDetermination
{
    public function __construct(
        public TaxTreatment $treatment,
        /** Basis points: 2700 is 27%. */
        public int $rateBps,
        /**
         * The wording a zero-rated document has to quote. Empty on a domestic
         * supply, which needs no basis beyond the rate itself.
         */
        public string $reference,
    ) {}
}
