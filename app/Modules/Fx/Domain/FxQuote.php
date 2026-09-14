<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use Illuminate\Support\Carbon;

/**
 * One quotation: how much forint `unit` of a currency was worth on a day.
 *
 * The rate is a decimal string, not a float. A rate multiplies money, so a
 * binary rounding error here is a rounding error in an amount someone pays —
 * conversions run on bcmath.
 *
 * `observedAt` is when the source was *asked*, set by the adapter rather than
 * by whoever writes the row. That distinction decides which of two quotations
 * for the same day stands, and it has to: two loads can overlap — a manual
 * backfill beside the scheduled run — and the one that started earlier can
 * finish later. Stamped at insert time, the older reading would then be the
 * newer row, and a correction would lose to the figure it corrected, on a
 * table with no UPDATE grant to put it right.
 */
final readonly class FxQuote
{
    public function __construct(
        public string $currency,
        public int $unit,
        public string $rate,
        public string $quoteDate,
        public string $source,
        public Carbon $observedAt,
    ) {}
}
