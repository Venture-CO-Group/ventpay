<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Someone tried to change a plan version that has been published.
 *
 * The database refuses this too — the point of raising it here is that the
 * caller gets a sentence instead of a constraint violation, and the answer is
 * always the same: draft a new version (specifikáció 8.2).
 */
final class PlanVersionPublished extends RuntimeException implements Conflict
{
    public function problemType(): string
    {
        return 'plan-version-published';
    }

    public static function of(string $versionId): self
    {
        return new self(
            "Plan version {$versionId} is published and cannot be changed. Draft a new version instead."
        );
    }
}
