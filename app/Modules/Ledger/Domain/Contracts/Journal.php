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
     * The horizon: entries written by transactions below this are settled.
     *
     * Read once and passed to every call of one request, so the page, the
     * trial balance and the completeness flag describe the SAME set. Read
     * separately they would each take their own snapshot, and an entry
     * committing between two of them would appear in the balance while
     * missing from the pages — which is exactly the thing the balance is on
     * every page to let a reader check.
     */
    public function settledBelow(): int;

    /**
     * Entries in posting order, oldest first, from the cursor.
     *
     * A cursor obtained inside a transaction that also WROTE to the journal
     * must not outlive that transaction. Its own entries are settled from its
     * point of view, so a cursor can be handed back past one of them — and if
     * the transaction then rolls back, that entry never existed while the
     * cursor still points beyond it, so a later export starting there would
     * step over entries that do. The HTTP path cannot reach this: a read-only
     * transaction is never assigned an id, so nothing it reads counts as its
     * own. An in-process caller that posts and exports together can, and this
     * is the rule for it.
     *
     * @param  string|null  $cursor  opaque; what a previous page returned
     * @param  int  $limit  entries per page, capped by the implementation
     */
    public function page(
        ?string $cursor,
        int $limit,
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?int $settledBelow = null,
    ): JournalPage;

    /**
     * Debit and credit totals per account, in HUF, over a window.
     *
     * @return array<string, array{debit: int, credit: int}> account code → totals
     */
    public function trialBalance(?Carbon $from = null, ?Carbon $to = null, ?int $settledBelow = null): array;

    /**
     * Whether the window holds entries the horizon is still withholding.
     *
     * Without this a reader cannot tell "that is everything" from "that is
     * everything that has settled": both end with a null cursor. One stuck
     * `idle in transaction` connection is enough to make an export quietly
     * short, for as long as it stays stuck.
     *
     * It reports what is VISIBLE and held back. An entry whose transaction has
     * not committed is not visible to anyone, so no reader can count it — that
     * one shows up the moment it commits, which is the same guarantee the
     * cursor gives.
     */
    public function withheld(?Carbon $from = null, ?Carbon $to = null, ?int $settledBelow = null): bool;

    /**
     * Net revenue (credits less debits on accounts of type revenue) per UTC
     * calendar day in `[$from, $to)`, in forint minor units. Days without
     * entries are absent. Only settled entries, like every other read here.
     *
     * @return array<string, int> `Y-m-d` => HUF minor units
     */
    public function revenueByDay(Carbon $from, Carbon $to, ?int $settledBelow = null): array;
}
