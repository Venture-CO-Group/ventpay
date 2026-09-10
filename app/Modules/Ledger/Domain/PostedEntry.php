<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

/**
 * What the ledger wrote: an identity a caller can reference later, and nothing
 * mutable.
 */
final readonly class PostedEntry
{
    public function __construct(
        public string $id,
        public int $sequence,
        public ?string $reversesEntryId = null,
    ) {}
}
