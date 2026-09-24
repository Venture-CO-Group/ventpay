<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The process is not in a state the override applies to: ended, or — for a
 * reschedule — waiting on the customer, whose step has to come first.
 */
final class DunningNotOverridable extends RuntimeException implements Conflict
{
    public static function because(string $processId, string $state, string $action): self
    {
        return new self("Dunning process {$processId} is {$state}; it cannot be {$action}.");
    }

    public function problemType(): string
    {
        return 'dunning-not-overridable';
    }
}
