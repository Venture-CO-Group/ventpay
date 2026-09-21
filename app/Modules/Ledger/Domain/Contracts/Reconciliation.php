<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\Reconciliation\ReconciliationOutcome;
use App\Modules\Platform\Domain\Money\Currency;
use Illuminate\Support\Carbon;

/**
 * Specifikáció 14.5: the provider's books against ours, daily.
 *
 * It finds differences and writes them down. It does not fix them — the
 * prohibition on smoothing a difference with a correcting entry is the whole
 * discipline here, because a correction written by the thing that found the
 * difference explains nothing and hides everything, and next month starts from
 * a number that agrees with itself for no reason.
 */
interface Reconciliation
{
    /**
     * Compares one window and records what it found.
     *
     * Idempotent on the window: running it twice on the same day re-reads the
     * provider and replaces that window's findings, rather than producing a
     * second set of the same rows.
     */
    public function run(Carbon $from, Carbon $until, Currency $currency): ReconciliationOutcome;

    /**
     * A person's account of why a difference is not a problem.
     *
     * Required before a month can close, and required to be a person: an
     * explanation is the one thing in this flow that cannot be generated.
     */
    public function explain(string $itemId, string $explanation, string $explainedBy): void;

    /**
     * Closes an accounting month.
     *
     * Refused while any item in it is still open. That refusal is the reason
     * the table exists.
     */
    public function close(int $year, int $month, string $closedBy): void;

    /**
     * Opens a month that was closed, with a reason and a name.
     *
     * A close is a statement that a month's figures are final, and the
     * statement can be wrong: a mistyped month, a report read the wrong way
     * round. Without a way back, every later month rests on an endpoint that
     * was never true.
     *
     * What this is NOT is an editable close. The close stays on record and
     * the reopening is written beside it, so a reader sees both. Refused when
     * the month is not closed, when it has already been reopened, and — the
     * one that is easy to miss — when a LATER month is closed: that close
     * asserted this month was final, and pulling the ground out from under it
     * would leave nothing anywhere saying the later month needs looking at
     * again.
     *
     * After it, the month is exactly as open as it was before the close: runs
     * may write into it once more, and closing it again re-runs the coverage
     * check — against the runs that exist, INCLUDING the ones from before the
     * close. Reopening does not invalidate them (owner decision, 2026-09-21):
     * when only the month NUMBER was wrong there is nothing to re-run, and
     * demanding a fresh one would strand the month until the daily job came
     * round. When the FIGURES were wrong, reconciling again is the operator's
     * job and this does not do it for them.
     *
     * Commits on the owner connection, so it cannot be called from inside a
     * transaction: a caller's rollback would take back the audit line and
     * leave the reopening standing.
     */
    public function reopen(int $year, int $month, string $reason, string $reopenedBy): void;

    public function isClosed(int $year, int $month): bool;
}
