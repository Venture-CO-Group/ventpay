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
use App\Modules\Reporting\Domain\StatementCouldNotBeQueued;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Throwable;

/**
 * Records a request for a statement file, audits it and queues the generation —
 * once per distinct request (M7.11). The audit line names the currency, the
 * period and the format, never a figure.
 */
final readonly class QueuedCurrencyStatementExports implements CurrencyStatementExports
{
    /** Added to the job timeout: a queued row older than both is stuck, not running. */
    private const MARGIN_SECONDS = 60;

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

        $notBefore = CarbonImmutable::now()->subSeconds(GenerateCurrencyStatement::timeoutSeconds() + self::MARGIN_SECONDS);
        $key = [$adminSubject, $currency, $period->year, $period->month, $format, $locale];

        // Only a YOUNG queued twin is reused: past the job timeout (and a margin) its worker is gone.
        $twin = $this->store->youngQueuedStatement(...$key, notBefore: $notBefore);

        if ($twin !== null) {
            return $twin;
        }

        [$export, $created] = $this->claim($key, $notBefore);

        // A twin that won the race owns the audit line and the queue message.
        if (! $created) {
            return $export;
        }

        // Audited before the queue is touched: the request happened either way.
        $this->audit->record('currency_statement.requested', 'report_export', $export->id, $this->actors->actor(), [
            'currency' => $currency, 'period' => $period->label(), 'format' => $format->value,
        ]);

        try {
            $pending = GenerateCurrencyStatement::dispatch($export->id, $this->tenants->id(), $this->tenants->mode());
            // The message leaves when the pending dispatch is destroyed: do it inside the try.
            unset($pending);
        } catch (Throwable $e) {
            // A row nobody will ever work holds the key for as long as it lives: fail it now.
            $this->store->markFailed($export->id);
            $this->audit->record('currency_statement.queue_failed', 'report_export', $export->id, $this->actors->actor(), [
                'currency' => $currency, 'period' => $period->label(), 'format' => $format->value,
            ]);

            throw StatementCouldNotBeQueued::because($e);
        }

        return $export;
    }

    /**
     * Stale twins failed first (frees the partial index), then the insert. A racing twin makes the
     * insert throw a unique violation: its row is the answer — or, if it failed meanwhile, ONE more try.
     *
     * @param  array{0: string, 1: string, 2: int, 3: int, 4: ReportFormat, 5: string}  $key
     * @return array{0: ReportExport, 1: bool} the row, and whether THIS call created it
     */
    private function claim(array $key, CarbonImmutable $notBefore): array
    {
        [$adminSubject, $currency, $year, $month, $format, $locale] = $key;

        for ($attempt = 1; ; $attempt++) {
            $this->store->failStaleQueuedStatements(...$key, notBefore: $notBefore);

            try {
                // A savepoint of its own: the violation of a racing twin must not poison an enclosing transaction.
                return [$this->database->connection()->transaction(
                    fn (): ReportExport => $this->store->insert($adminSubject, $year, $month, $format, $locale, $currency),
                ), true];
            } catch (UniqueConstraintViolationException $e) {
                $twin = $this->store->youngQueuedStatement(...$key, notBefore: $notBefore);

                if ($twin !== null) {
                    return [$twin, false];
                }

                if ($attempt >= 2) {
                    throw StatementCouldNotBeQueued::because($e);
                }
            }
        }
    }

    public function recent(string $adminSubject, int $limit = 10): array
    {
        return $this->store->recentStatements($adminSubject, $limit);
    }
}
