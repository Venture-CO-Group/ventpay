<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Statement\StatementBundle;

/**
 * The per-currency statements of one month (M7.11), read from the ledger inside
 * the bound tenant and world. Read-only: nothing here writes.
 */
interface CurrencyStatements
{
    public function forPeriod(ReportPeriod $period): StatementBundle;
}
