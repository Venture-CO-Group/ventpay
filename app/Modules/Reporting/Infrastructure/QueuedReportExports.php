<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Reporting\Application\GenerateAccountingReport;
use App\Modules\Reporting\Domain\Accounting\Export\ReportExport;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\ReportExportJobs;
use App\Modules\Reporting\Domain\Contracts\ReportExports;

/**
 * Records a request for a report file, audits it and queues the generation.
 * The audit line names the period and the format — never a figure.
 */
final readonly class QueuedReportExports implements ReportExports
{
    public function __construct(
        private ReportExportJobs $store,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
    ) {}

    public function request(string $adminSubject, ReportPeriod $period, ReportFormat $format, string $locale): ReportExport
    {
        $export = $this->store->insert($adminSubject, $period->year, $period->month, $format, $locale);

        $this->audit->record('report_export.requested', 'report_export', $export->id, $this->actors->actor(), [
            'period' => $period->label(), 'format' => $format->value,
        ]);

        GenerateAccountingReport::dispatch($export->id, $this->tenants->id(), $this->tenants->mode());

        return $export;
    }

    public function find(string $adminSubject, string $id): ?ReportExport
    {
        return $this->store->find($adminSubject, $id);
    }

    public function recent(string $adminSubject, int $limit = 10): array
    {
        return $this->store->recent($adminSubject, $limit);
    }
}
