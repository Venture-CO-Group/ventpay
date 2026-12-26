<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\Accounting\AccountingReportBundle;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;

/**
 * The accounting report of a month (M7.10): trial balance, VAT analytics,
 * fiscal document list, provider fees and reconciliation.
 *
 * Read-only, and it reads the BOUND tenant's BOUND world — live unless the
 * caller bound the test world on purpose. Other modules are reached only
 * through their Domain queries.
 */
interface AccountingReports
{
    public function bundle(ReportPeriod $period): AccountingReportBundle;
}
