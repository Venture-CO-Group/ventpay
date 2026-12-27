<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\Accounting\Export\ReportExport;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\StatementCouldNotBeQueued;

/**
 * The statement files, for the people who ask for them (M7.11): the same
 * `report_exports` rows as the accounting report's, told apart by the currency.
 *
 * Saving is IDEMPOTENT: the same administrator asking again for the same
 * currency, month, format and language gets the row that is already queued AND
 * young — not a second queue message. A queued row older than the job timeout
 * (plus a margin) is stuck: it is marked failed and a fresh one is queued. A
 * finished file is never reused: the ledger may have moved since.
 */
interface CurrencyStatementExports
{
    /**
     * @throws \InvalidArgumentException for a format other than CSV or PDF, or a currency the platform does not know
     * @throws StatementCouldNotBeQueued when the queue refused it (the row is marked failed)
     */
    public function request(string $adminSubject, string $currency, ReportPeriod $period, ReportFormat $format, string $locale): ReportExport;

    /**
     * Newest first.
     *
     * @return list<ReportExport>
     */
    public function recent(string $adminSubject, int $limit = 10): array;
}
