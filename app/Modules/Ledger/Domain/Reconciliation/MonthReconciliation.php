<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Reconciliation;

use Illuminate\Support\Carbon;

/**
 * Where a month stands against the provider: the runs that touch it, how far
 * the completed ones reach, and the differences nobody has explained yet.
 */
final readonly class MonthReconciliation
{
    /**
     * @param  list<ReconciliationRunRow>  $runs
     */
    public function __construct(
        public int $year,
        public int $month,
        public bool $closed,
        /** The completed runs leave no hole in the month. */
        public bool $covered,
        /** The instant the unbroken coverage reaches; null when nothing covers its start. */
        public ?Carbon $coveredUntil,
        public int $openItems,
        public array $runs,
    ) {}

    /**
     * Whether a close would be accepted: the whole month compared, and every
     * difference in it accounted for. The close itself decides again.
     */
    public function closable(): bool
    {
        return ! $this->closed && $this->covered && $this->openItems === 0;
    }
}
