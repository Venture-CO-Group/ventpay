<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Query;

/**
 * A page of journal entries and the cursor that continues it.
 *
 * Cursor, never offset (specifikáció 18.2). An offset page over an
 * append-only table shifts under the reader: entries are posted while the
 * reader pages, and `offset 100` then means a different hundred than it did a
 * second ago — the reader silently skips entries, which in a ledger export is
 * missing money.
 */
final readonly class JournalPage
{
    /**
     * @param  list<JournalEntryRow>  $entries
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor,
    ) {}
}
