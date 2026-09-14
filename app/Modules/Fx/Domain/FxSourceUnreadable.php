<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use RuntimeException;
use Throwable;

/**
 * The rate source answered something this adapter cannot read.
 *
 * Distinct from "there is no quotation for that currency": that is an answer,
 * and the staleness rule knows what to do with it. This is the absence of an
 * answer, and the only correct response is to leave yesterday's quotation
 * standing and try again — never to write a rate derived from a document we
 * did not understand.
 */
final class FxSourceUnreadable extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "The exchange rate source could not be read: {$reason}. Yesterday's quotation stands; "
            .'a rate assembled from a document we did not understand is a rate nobody published.',
            previous: $previous,
        );
    }
}
