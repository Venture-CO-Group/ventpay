<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\Query\JournalPage;
use Illuminate\Support\Carbon;

/**
 * What reporting may ask the ledger (specifikáció 18.1).
 *
 * Read-only by construction: there is no method here that writes, and the
 * append-only grant on `journal_lines` would refuse one anyway. The module
 * boundary matters more here than almost anywhere else — a reporting query
 * that touched `journal_entries` directly would be one refactor away from
 * a correction that the ledger never saw.
 */
interface Journal
{
    /**
     * Entries in posting order, oldest first, from the cursor.
     *
     * @param  string|null  $cursor  opaque; what a previous page returned
     * @param  int  $limit  entries per page, capped by the implementation
     */
    public function page(?string $cursor, int $limit, ?Carbon $from = null, ?Carbon $to = null): JournalPage;

    /**
     * Debit and credit totals per account, in HUF, over a window.
     *
     * @return array<string, array{debit: int, credit: int}> account code → totals
     */
    public function trialBalance(?Carbon $from = null, ?Carbon $to = null): array;
}
