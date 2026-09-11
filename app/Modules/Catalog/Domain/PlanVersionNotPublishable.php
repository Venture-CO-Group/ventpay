<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The version is not ready to be frozen.
 *
 * A state conflict, not a malformed request: the caller sent nothing wrong,
 * the version simply has not got what publishing would make permanent.
 */
final class PlanVersionNotPublishable extends RuntimeException implements Conflict
{
    public static function withoutPrice(string $versionId): self
    {
        return new self("Plan version {$versionId} has no price, and a version with no price can be subscribed to.");
    }

    public static function withoutTiers(string $versionId): self
    {
        return new self("Plan version {$versionId} has a tiered price with no tiers, which publishing would freeze.");
    }

    public function problemType(): string
    {
        return 'plan-version-not-publishable';
    }
}
