<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\Accounting\Export\ReportExport;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;

/**
 * The accounting report's files, for the people who ask for them (M7.10).
 *
 * Bound tenant and bound world, like every read here. Every read names the
 * requesting administrator: a file is for the person who asked for it, and
 * anybody else's id is "not there".
 */
interface ReportExports
{
    /**
     * Records the request and queues its generation. The queue is the
     * reporting queue — never the payments queue: a report must not slow the
     * collection of money.
     */
    public function request(string $adminSubject, ReportPeriod $period, ReportFormat $format, string $locale): ReportExport;

    public function find(string $adminSubject, string $id): ?ReportExport;

    /**
     * Newest first.
     *
     * @return list<ReportExport>
     */
    public function recent(string $adminSubject, int $limit = 10): array;
}
