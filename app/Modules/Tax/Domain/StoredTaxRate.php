<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * A rate as it is kept: basis points, and the row it came from.
 *
 * Basis points rather than a decimal fraction — 27% is 2700 — so the
 * multiplication into an amount stays integer arithmetic all the way. A
 * percentage held as 0.27 is a float on the tax line, which is the same
 * prohibition as a float on the amount, one step removed.
 */
final readonly class StoredTaxRate
{
    public function __construct(
        public string $id,
        public string $country,
        public string $kind,
        public int $rateBps,
        public string $validFrom,
        public ?string $validTo,
        /**
         * The rate's own name inside its kind (`reduced_5`, `reduced_18` —
         * v1.36.0), or null for the kind's one uncoded row.
         */
        public ?string $code = null,
    ) {}
}
