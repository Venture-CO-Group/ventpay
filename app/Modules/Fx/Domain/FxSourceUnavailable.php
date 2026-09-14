<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use RuntimeException;
use Throwable;

/**
 * The source did not deliver a usable answer at all.
 *
 * Separate from FxSourceUnreadable on purpose, and the separation is what lets
 * the daily load be tolerant in one direction and not the other. A quotation
 * whose own fields make no sense is *that currency's* problem: the rest of the
 * day's currencies load, and the run fails at the end naming what it skipped.
 *
 * Everything that is a property of the *answer* rather than of a quotation
 * belongs here — the service down, an error status, a body that is not a rate
 * document, a body too large to be one. None of those is a per-currency fact:
 * they repeat identically for every currency, so asking once per currency,
 * three attempts deep, is eighteen requests to something that already said no.
 */
final class FxSourceUnavailable extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "The exchange rate source gave no usable answer: {$reason}. Yesterday's quotation stands.",
            previous: $previous,
        );
    }
}
