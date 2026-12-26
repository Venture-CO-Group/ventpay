<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatements;
use App\Modules\Reporting\Domain\Statement\StatementBundle;

/**
 * Reads the statements of a tenant in ONE world — the LIVE one unless the
 * caller names the test world on purpose (M7.11, as the accounting report).
 */
final readonly class CurrencyStatementRunner
{
    public function __construct(
        private TenantContext $tenants,
        private Tenants $tenantRecords,
        private CurrencyStatements $statements,
    ) {}

    /** The month, drawn in the tenant's own calendar. */
    public function runMonth(string $tenantId, int $year, int $month, Mode $mode = Mode::Live): StatementBundle
    {
        return $this->tenants->runFor(
            $tenantId,
            fn (): StatementBundle => $this->statements->forPeriod(new ReportPeriod($year, $month, $this->tenantRecords->timezone())),
            $mode,
        );
    }
}
