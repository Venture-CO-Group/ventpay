<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use RuntimeException;
use Throwable;

/**
 * The service could not be reached and nothing usable is on file.
 *
 * Deliberately not "invalid". The service is unavailable often enough that
 * specifikáció 11.3 plans for it, and the two must never merge: an unreachable
 * service turned into "not valid" charges VAT to a business that is entitled to
 * reverse charge, on every invoice, for as long as the outage lasts — and each
 * one is a document that has to be corrected afterwards.
 */
final class ViesUnavailable extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "The VAT number could not be verified: {$reason}. No cached check is recent enough to stand "
            .'in, and an unverified number is not the same as an invalid one.',
            previous: $previous,
        );
    }
}
