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

    public function isClosed(int $year, int $month): bool;
}
