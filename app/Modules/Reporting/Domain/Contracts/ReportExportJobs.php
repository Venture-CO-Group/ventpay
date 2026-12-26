<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\Accounting\Export\ReportExport;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use Carbon\CarbonImmutable;

/**
 * The exports table, inside the tenant and world that are bound: what the
 * request path writes and the generating job reads — by id alone.
 */
interface ReportExportJobs
{
    /**
     * A NULL currency is an accounting report. A currency is a statement (M7.11),
     * and at most one such row per asker, currency, month, format and language
     * may be queued at a time: the second insert throws a unique violation.
     */
    public function insert(string $adminSubject, int $year, int $month, ReportFormat $format, string $locale, ?string $currency = null): ReportExport;

    /**
     * The statement the same asker already has for these parameters — queued,
     * or ready and not yet expired — which a repeated request is answered with.
     */
    public function reusableStatement(string $adminSubject, string $currency, int $year, int $month, ReportFormat $format, string $locale, CarbonImmutable $now): ?ReportExport;

    /** Null for anything that is not THIS administrator's export here. */
    public function find(string $adminSubject, string $id): ?ReportExport;

    /**
     * The accounting reports, newest first. Statements are not in this list.
     *
     * @return list<ReportExport>
     */
    public function recent(string $adminSubject, int $limit): array;

    /**
     * The currency statements, newest first.
     *
     * @return list<ReportExport>
     */
    public function recentStatements(string $adminSubject, int $limit): array;

    public function findForJob(string $id): ?ReportExport;

    /** False when the row is no longer `queued` (a duplicate delivery failed it): the caller then owns a file nobody tracks. */
    public function markReady(string $id, string $path, CarbonImmutable $expiresAt, bool $provisional): bool;

    public function markFailed(string $id): void;

    /**
     * Rows past their expiry, removed — the caller deletes the files.
     *
     * @return list<string> paths of the files to delete
     */
    public function pruneExpired(CarbonImmutable $now): array;
}
