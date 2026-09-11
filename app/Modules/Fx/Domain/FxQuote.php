<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

/**
 * One quotation: how much forint `unit` of a currency was worth on a day.
 *
 * The rate is a decimal string, not a float. A rate multiplies money, so a
 * binary rounding error here is a rounding error in an amount someone pays —
 * conversions run on bcmath.
 */
final readonly class FxQuote
{
    public function __construct(
        public string $currency,
        public int $unit,
        public string $rate,
        public string $quoteDate,
        public string $source,
        /**
         * True when this is the last known quote rather than the day's own
         * (spec 7.3). A stale quote may still be used, but never silently.
         */
        public bool $stale = false,
    ) {}
}
