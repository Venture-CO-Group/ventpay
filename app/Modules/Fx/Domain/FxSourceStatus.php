<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use App\Modules\Platform\Domain\ConnectionOutcome;

/**
 * What the connectors screen shows of the FX source: its name, the newest
 * quotation's day and how many days old that is. A decision of the converter
 * (`max_stale_days`) is carried so the screen can say "fresh" or "stale" in
 * the same breath, not recompute it.
 */
final readonly class FxSourceStatus
{
    public function __construct(
        /** The configured source: `mnb`, or `null` when none is. */
        public string $source,
        public ?string $latestQuoteDate,
        public ?int $ageDays,
        public int $maxStaleDays,
        public ConnectionOutcome $outcome,
    ) {}
}
