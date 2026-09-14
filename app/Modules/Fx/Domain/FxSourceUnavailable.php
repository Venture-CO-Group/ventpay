<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use RuntimeException;
use Throwable;

/**
 * The rate source could not be reached at all.
 *
 * Separate from FxSourceUnreadable on purpose, and the separation is what lets
 * the daily load be tolerant in one direction and not the other. A quotation
 * this adapter cannot parse is *that currency's* problem: the rest of the day's
 * currencies load, and the run fails at the end naming what it had to skip. A
 * service that is down is not a per-currency problem — asking it once per
 * currency, three attempts deep, is eighteen requests to something that has
 * already said no.
 */
final class FxSourceUnavailable extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "The exchange rate source could not be reached: {$reason}. Yesterday's quotation stands.",
            previous: $previous,
        );
    }
}
