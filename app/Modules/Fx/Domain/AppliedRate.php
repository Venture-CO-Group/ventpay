<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

/**
 * One quotation a conversion actually consulted, kept as evidence.
 *
 * The row's id is the citation; the rate and the unit are here too so that a
 * question a year later — "what did we multiply by?" — has an answer without a
 * join, and so that the answer cannot drift from the number that was used.
 */
final readonly class AppliedRate
{
    public function __construct(
        public string $rateId,
        public string $currency,
        public string $rate,
        public int $unit,
        public string $quoteDate,
    ) {}
}
