<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use App\Modules\Reporting\Application\GenerateCurrencyStatement;
use App\Modules\Reporting\Domain\Accounting\Export\ReportExport;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatementExports;
use App\Modules\Reporting\Domain\Contracts\ReportExportJobs;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * Records a request for a statement file, audits it and queues the generation —
 * once per distinct request (M7.11). The audit line names the currency, the
 * period and the format, never a figure.
 */
final readonly class QueuedCurrencyStatementExports implements CurrencyStatementExports
{
    /** @var list<ReportFormat> */
    private const FORMATS = [ReportFormat::Csv, ReportFormat::Pdf];

    public function __construct(
        private ReportExportJobs $store,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private Currencies $currencies,
        private DatabaseManager $database,
    ) {}

    public function request(string $adminSubject, string $currency, ReportPeriod $period, ReportFormat $format, string $locale): ReportExport
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException("A currency statement is a CSV or a PDF, not {$format->value}.");
        }

        try {
            $currency = $this->currencies->get($currency)->code;
        } catch (UnknownCurrency) {
            throw new InvalidArgumentException('The platform does not know that currency.');
        }

        $existing = $this->store->reusableStatement($adminSubject, $currency, $period->year, $period->month, $format, $locale, CarbonImmutable::now());

        if ($existing !== null) {
            return $existing;
        }

        try {
            // A savepoint of its own: the unique violation of a racing twin must not
            // poison an enclosing transaction.
            $export = $this->database->connection()->transaction(
                fn (): ReportExport => $this->store->insert($adminSubject, $period->year, $period->month, $format, $locale, $currency),
            );
        } catch (UniqueConstraintViolationException $e) {
            // The twin won the race: its row is the answer.
            return $this->store->reusableStatement($adminSubject, $currency, $period->year, $period->month, $format, $locale, CarbonImmutable::now())
                ?? throw $e;
        }

        $this->audit->record('currency_statement.requested', 'report_export', $export->id, $this->actors->actor(), [
            'currency' => $currency, 'period' => $period->label(), 'format' => $format->value,
        ]);

        GenerateCurrencyStatement::dispatch($export->id, $this->tenants->id(), $this->tenants->mode());

        return $export;
    }

    public function recent(string $adminSubject, int $limit = 10): array
    {
        return $this->store->recentStatements($adminSubject, $limit);
    }
}
