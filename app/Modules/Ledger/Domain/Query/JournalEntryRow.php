<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Query;

use Illuminate\Support\Carbon;

/**
 * One journal entry as a reader sees it, with its lines.
 */
final readonly class JournalEntryRow
{
    /**
     * @param  list<JournalLineRow>  $lines
     */
    public function __construct(
        public string $id,
        public int $sequence,
        public Carbon $occurredAt,
        public string $description,
        public string $currency,
        public int $totalMinor,
        public bool $manual,
        public ?string $reversesEntryId,
        public array $lines,
    ) {}
}
