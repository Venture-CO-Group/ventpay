<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A pass holds a live claim: an attempt is at the provider right now, and an
 * override would race it.
 */
final class DunningAttemptInFlight extends RuntimeException implements Conflict
{
    public static function on(string $processId): self
    {
        return new self("An attempt on dunning process {$processId} is in progress; try again once it has answered.");
    }

    public function problemType(): string
    {
        return 'dunning-attempt-in-flight';
    }
}
