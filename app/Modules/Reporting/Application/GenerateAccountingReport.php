<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Reporting\Domain\Contracts\ReportExportJobs;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Generates one accounting report file (M7.10).
 *
 * SCALARS ONLY in the constructor (the queued-jobs contract test): the row
 * `report_exports` carries the period, the format and the locale. The tenant
 * and the world travel because a worker has none bound, and every statement
 * — the file's too — runs inside `TenantContext::runFor()`.
 *
 * NEVER THE `payments` QUEUE (and the report queue is its own config key): a
 * month-end report over a big ledger must not delay collecting money.
 */
final class GenerateAccountingReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * A month of a big ledger is slow, not endless: a killed worker must not
     * leave `queued` forever. Set in the constructor, BELOW the Redis
     * queue's `retry_after` (Horizon runs it there): a run longer than that is redelivered by the broker while
     * it is still going.
     */
    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $exportId,
        public readonly string $tenantId,
        public readonly Mode $mode,
    ) {
        $this->onQueue((string) Config::get('ventpay.reports.queue', 'default'));

        $retryAfter = (int) Config::get('queue.connections.redis.retry_after', 90);
        $this->timeout = max(10, min(300, $retryAfter - 15));
    }

    public function handle(
        TenantContext $tenants,
        ReportExportJobs $exports,
        AccountingReportRunner $runner,
        ReportFileWriter $files,
    ): void {
        $tenants->runFor($this->tenantId, function () use ($exports, $runner, $files): void {
            $disk = Storage::disk('local');

            foreach ($exports->pruneExpired(CarbonImmutable::now()) as $path) {
                $disk->delete($path);
            }

            $export = $exports->findForJob($this->exportId);

            // Gone, or already done: a redelivered message changes nothing. A
            // statement row (M7.11) is another job's: never turned into a month report.
            if ($export === null || $export->status !== 'queued' || $export->currency !== null) {
                return;
            }

            $path = sprintf('reports/%s/%s/%s.%s', $this->tenantId, $this->mode->value, $export->id, $export->format->value);

            try {
                $bundle = $runner->runMonth($this->tenantId, $export->year, $export->month, $this->mode);
                $files->write(app(ReportDocumentBuilder::class)->build($bundle, $export->locale), $export->format, $path);

                $ready = $exports->markReady(
                    $export->id,
                    $path,
                    CarbonImmutable::now()->addHours((int) Config::get('ventpay.reports.file_hours', 24)),
                    $bundle->meta->provisional,
                );

                // The row was no longer `queued` (a duplicate delivery failed it while
                // this run was writing): the file just written has no owner. Delete it.
                if (! $ready) {
                    $disk->delete($path);
                }
            } catch (Throwable $e) {
                // The class, never the message: a message can carry a bound value.
                Log::warning('An accounting report failed.', ['export_id' => $export->id, 'exception' => $e::class]);
                $disk->delete($path);
                $exports->markFailed($export->id);
            }
        }, $this->mode);
    }

    /**
     * A worker that died or timed out: the catch above never ran, so the row
     * would stay `queued` and the screen would poll for ever. Mark it failed.
     */
    public function failed(Throwable $e): void
    {
        Log::warning('An accounting report job died.', ['export_id' => $this->exportId, 'exception' => $e::class]);

        app(TenantContext::class)->runFor($this->tenantId, function (): void {
            $exports = app(ReportExportJobs::class);
            $export = $exports->findForJob($this->exportId);

            if ($export !== null && $export->status === 'queued') {
                $exports->markFailed($export->id);
                Storage::disk('local')->delete(sprintf('reports/%s/%s/%s.%s', $this->tenantId, $this->mode->value, $export->id, $export->format->value));
            }
        }, $this->mode);
    }
}
