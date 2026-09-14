<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use RuntimeException;

/**
 * The newest quotation is older than the system is allowed to work with
 * (specifikáció 7.3, `FX_MAX_STALE_DAYS`).
 *
 * A refusal rather than an estimate, and it is the whole point of the
 * threshold: the alternative is an invoice issued at a rate nobody published,
 * carrying a forint figure a tax authority will read as a statement of fact.
 * The document waits; the number is not invented.
 */
final class FxRateTooOld extends RuntimeException
{
    public static function for(string $currency, string $quoteDate, string $asked, int $allowed): self
    {
        return new self(
            "The newest {$currency} quotation is from {$quoteDate}, asked for {$asked}, and the "
            ."threshold is {$allowed} day(s). A rate is not estimated: a document issued on a made-up "
            .'rate states a forint figure nobody published.'
        );
    }
}
