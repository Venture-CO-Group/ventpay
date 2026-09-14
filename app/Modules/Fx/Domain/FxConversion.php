<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A converted amount, and the evidence for it.
 *
 * The quotations travel with the money because the specification asks that an
 * amount be reconstructible afterwards: which day's quotation, at what
 * multiplier. Without them a figure in the ledger is a number somebody computed
 * once, and a question about it a year later has no answer.
 *
 * There is a *list* of them, and that is the correction this makes. A
 * conversion between two foreign currencies consults two quotations — one in
 * the multiplier, one in the divisor — and recording only the first is worse
 * than recording nothing, because it looks like a complete citation. Worse
 * still when the two quotations are from different days: the id would then
 * name one day and the conversion claim another, and the record would
 * contradict itself while looking authoritative.
 *
 * The list is empty when nothing was consulted (same currency in and out), and
 * holds one entry when the other side was the book currency — which is quoted
 * against itself at one and is therefore not a row anybody could get wrong.
 */
final readonly class FxConversion
{
    /**
     * @param  list<AppliedRate>  $rates  in the order applied: the amount's own
     *                                    currency first, the target second
     */
    public function __construct(
        public Money $amount,
        /**
         * The day the conversion was asked for. Here rather than left to the
         * caller because `stale` says a quotation is older than this day
         * without saying by how much, and "how much" is the whole question
         * when somebody asks a year later.
         */
        public string $askedFor,
        public array $rates = [],
        /**
         * True when any quotation used is older than the day asked for
         * (specifikáció 7.3): a weekend, a holiday, or a feed that has not
         * delivered. Usable, never silent.
         */
        public bool $stale = false,
    ) {}

    /**
     * The `fx_rates` ids this used — what a caller stores as evidence.
     *
     * @return list<string>
     */
    public function rateIds(): array
    {
        return array_map(fn (AppliedRate $rate): string => $rate->rateId, $this->rates);
    }

    /**
     * The oldest quotation day applied, or null when none was consulted.
     *
     * The oldest rather than the newest: it is the one that decides how stale
     * the result is, and a reader asking "how current is this figure" is asking
     * about the weakest link, not the strongest.
     */
    public function quoteDate(): ?string
    {
        $days = array_map(fn (AppliedRate $rate): string => $rate->quoteDate, $this->rates);

        return $days === [] ? null : min($days);
    }
}
