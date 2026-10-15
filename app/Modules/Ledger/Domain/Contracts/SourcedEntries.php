<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\SourcedEntry;

/**
 * The journal entry an event booked, found by the event's id (UI v2 U6).
 *
 * For explaining a figure — a payment's provider fee, the quotation a
 * document was converted at — from what the ledger ACTUALLY booked, so the
 * screen cannot disagree with the books. Read-only; the entry is immutable.
 */
interface SourcedEntries
{
    /**
     * @return SourcedEntry|null null while the event is not booked (yet), or when the id is not a uuid
     */
    public function forSourceEvent(string $sourceEventId): ?SourcedEntry;
}
