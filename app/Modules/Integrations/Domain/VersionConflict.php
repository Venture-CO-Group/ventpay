<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Optimistic concurrency (ADR 0003 §2): the caller's `expected_version` does
 * not match the row's current one — two tabs open on the same setup, or a
 * stale form resubmitted.
 */
final class VersionConflict extends RuntimeException implements Conflict
{
    public static function expected(int $expected, int $actual): self
    {
        return new self("Expected version {$expected}, but this integration setup is at version {$actual}.");
    }

    public function problemType(): string
    {
        return 'integration-setup-version-conflict';
    }
}
