<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A converted amount, and the evidence for it.
 *
 * The rate's id travels with the money because the specification asks that an
 * amount be reconstructible afterwards: which day's quotation, at what
 * multiplier. Without it a figure in the ledger is a number somebody computed
 * once, and a question about it a year later has no answer.
 */
final readonly class FxConversion
{
    public function __construct(
        public Money $amount,
        /**
         * The `fx_rates` row this used. Null only for a conversion that did
         * not happen — the same currency in and out, where no rate was
         * consulted and none should be recorded.
         */
        public ?string $rateId,
        public string $quoteDate,
        /**
         * True when the quotation used is older than the day asked for
         * (specifikáció 7.3): a weekend, a holiday, or a feed that has not
         * delivered. Usable, never silent.
         */
        public bool $stale = false,
    ) {}
}
