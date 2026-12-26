<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Reporting\Domain\Accounting\AccountingReportBundle;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\AccountingReports;

/**
 * Reads the accounting report for a tenant in ONE world — the LIVE one unless
 * the caller names the test world on purpose (M7.10: "live data only" is the
 * default, never a filter somebody has to remember).
 */
final readonly class AccountingReportRunner
{
    public function __construct(
        private TenantContext $tenants,
        private Tenants $tenantRecords,
        private AccountingReports $reports,
    ) {}

    public function run(string $tenantId, ReportPeriod $period, Mode $mode = Mode::Live): AccountingReportBundle
    {
        return $this->tenants->runFor($tenantId, fn (): AccountingReportBundle => $this->reports->bundle($period), $mode);
    }

    /** The month, drawn in the tenant's own calendar. */
    public function runMonth(string $tenantId, int $year, int $month, Mode $mode = Mode::Live): AccountingReportBundle
    {
        return $this->tenants->runFor(
            $tenantId,
            fn (): AccountingReportBundle => $this->reports->bundle(new ReportPeriod($year, $month, $this->tenantRecords->timezone())),
            $mode,
        );
    }
}
