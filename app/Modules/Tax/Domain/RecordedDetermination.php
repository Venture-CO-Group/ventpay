<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use InvalidArgumentException;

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
        /**
         * The country the supply was placed in (ISO 3166-1 alpha-2); null on a
         * decision that could not place it (a manual review). Additive: it was
         * recorded all along and only read back from M7.10 on.
         */
        public ?string $placeOfSupply = null,
    ) {
        // The column is a plain integer on Postgres — `unsignedInteger` does
        // not constrain there — and `rateLabel()` would print `-5.-5%` for
        // -550. A negative rate is corrupt data, so it is refused loudly.
        if ($rateBps < 0) {
            throw new InvalidArgumentException("A tax rate cannot be negative ({$rateBps} basis points).");
        }
    }

    /**
     * The rate as a person reads it: `2700` → `27%`, `550` → `5.5%`.
     *
     * INTEGER ARITHMETIC. Formatting is the backend's job (the front end does
     * not compute, CLAUDE.md §11), and `2700 / 100` in floating point is one
     * rate away from printing `5.499999%` beside a fiscal document. A property
     * test walks every value from 0 to 10 000 basis points back again.
     */
    public function rateLabel(): string
    {
        $whole = intdiv($this->rateBps, 100);
        $fraction = rtrim(str_pad((string) ($this->rateBps % 100), 2, '0', STR_PAD_LEFT), '0');

        return $whole.($fraction === '' ? '' : '.'.$fraction).'%';
    }
}
