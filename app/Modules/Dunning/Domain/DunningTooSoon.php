<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The card was asked too recently for an override to ask it again. Without a
 * floor, "now" clicked after every failure spends the schedule in hours — and
 * card networks count retries.
 */
final class DunningTooSoon extends RuntimeException implements Conflict
{
    public static function since(string $processId, int $hours): self
    {
        return new self("Dunning process {$processId}: the card was asked less than {$hours} hour(s) ago.");
    }

    public function problemType(): string
    {
        return 'dunning-too-soon';
    }
}
