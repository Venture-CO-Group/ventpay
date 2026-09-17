<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use RuntimeException;

/**
 * A stored charge the run rate cannot read.
 *
 * Its own type, because `InvalidArgumentException` renders as a 400
 * `invalid-request` — and the caller sent no interval. They would go and look
 * at their query parameters, find nothing wrong, and have no way to reach the
 * actual cause, which is a row in our database with a billing interval nobody
 * recognises.
 */
final class UnreportableCharge extends RuntimeException
{
    public static function interval(string $subscriptionId, string $interval): self
    {
        return new self(
            "Subscription {$subscriptionId} carries the billing interval '{$interval}', which the run rate cannot normalise."
        );
    }
}
