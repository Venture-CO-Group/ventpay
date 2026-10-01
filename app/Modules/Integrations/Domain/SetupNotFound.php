<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

use RuntimeException;

/**
 * No such setup in this tenant — the same shape `DunningProcessNotFound` is:
 * plain, not a `Conflict` or a `Forbidden`, because the HTTP layer answers it
 * with 404 directly rather than through `ProblemRenderer`.
 */
final class SetupNotFound extends RuntimeException
{
    public static function id(string $setupId): self
    {
        return new self("No integration setup {$setupId} in this tenant.");
    }
}
