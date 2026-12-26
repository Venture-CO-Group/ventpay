<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Providers;

use App\Modules\Reporting\Application\ReportFileWriter;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Contracts\AccountingReports;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatementExports;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatements;
use App\Modules\Reporting\Domain\Contracts\CustomerAccountReport;
use App\Modules\Reporting\Domain\Contracts\LedgerReport;
use App\Modules\Reporting\Domain\Contracts\MrrMovementReport;
use App\Modules\Reporting\Domain\Contracts\ReportExportJobs;
use App\Modules\Reporting\Domain\Contracts\ReportExports;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Reporting\Domain\Contracts\RevenueTrendReport;
use App\Modules\Reporting\Domain\Contracts\SubscriptionsReport;
use App\Modules\Reporting\Infrastructure\CompositeAccountingReports;
use App\Modules\Reporting\Infrastructure\CompositeCurrencyStatements;
use App\Modules\Reporting\Infrastructure\CompositeCustomerAccountReport;
use App\Modules\Reporting\Infrastructure\CompositeLedgerReport;
use App\Modules\Reporting\Infrastructure\CompositeMrrMovementReport;
use App\Modules\Reporting\Infrastructure\CompositeRevenueReport;
use App\Modules\Reporting\Infrastructure\CompositeRevenueTrendReport;
use App\Modules\Reporting\Infrastructure\CompositeSubscriptionsReport;
use App\Modules\Reporting\Infrastructure\DatabaseReportExports;
use App\Modules\Reporting\Infrastructure\Export\CsvReportWriter;
use App\Modules\Reporting\Infrastructure\Export\PdfReportWriter;
use App\Modules\Reporting\Infrastructure\Export\XlsxReportWriter;
use App\Modules\Reporting\Infrastructure\QueuedCurrencyStatementExports;
use App\Modules\Reporting\Infrastructure\QueuedReportExports;
use App\Providers\ModuleServiceProvider;

/**
 * Reporting module — Read-only consolidated ventOS API, MRR/ARR and exports.
 */
final class ReportingServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(ReportFileWriter::class, fn (): ReportFileWriter => new ReportFileWriter([
            ReportFormat::Csv->value => new CsvReportWriter,
            ReportFormat::Xlsx->value => new XlsxReportWriter,
            ReportFormat::Pdf->value => new PdfReportWriter,
        ]));
    }

    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            RevenueReport::class => CompositeRevenueReport::class,
            SubscriptionsReport::class => CompositeSubscriptionsReport::class,
            LedgerReport::class => CompositeLedgerReport::class,
            MrrMovementReport::class => CompositeMrrMovementReport::class,
            RevenueTrendReport::class => CompositeRevenueTrendReport::class,
            CustomerAccountReport::class => CompositeCustomerAccountReport::class,
            AccountingReports::class => CompositeAccountingReports::class,
            CurrencyStatements::class => CompositeCurrencyStatements::class,
            CurrencyStatementExports::class => QueuedCurrencyStatementExports::class,
            ReportExports::class => QueuedReportExports::class,
            ReportExportJobs::class => DatabaseReportExports::class,
        ];
    }
}
