<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A dispute cannot go there from here.
 *
 * The one that matters is moving out of `won` or `lost`: a resolved dispute
 * that reopens is a new dispute with its own reference, and merging the two
 * loses which evidence answered which.
 */
final class ForbiddenDisputeTransition extends RuntimeException implements Conflict
{
    public static function between(DisputeState $from, DisputeState $to): self
    {
        return new self(
            "A dispute cannot move from {$from->value} to {$to->value}. A resolved dispute that comes "
            .'back is a new dispute, with its own reference and its own evidence.'
        );
    }

    public function problemType(): string
    {
        return 'forbidden-dispute-transition';
    }
}
