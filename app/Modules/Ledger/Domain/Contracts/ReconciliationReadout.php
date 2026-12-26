<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\Reconciliation\MonthReconciliation;

/**
 * The reconciliation, read-only, for the accounting report (M7.10).
 *
 * It reads the runs the daily job already wrote and calls nobody: a report
 * that asked the provider would be a second reconciler with its own opinion.
 * Coverage is decided by the rule `Reconciliation::close()` enforces.
 */
interface ReconciliationReadout
{
    public function forMonth(int $year, int $month): MonthReconciliation;

    /**
     * The months with a standing close (not reopened), as `YYYY-MM`, in ONE
     * query — for a screen that marks twelve months at once.
     *
     * @return list<string>
     */
    public function closedMonths(): array;
}
