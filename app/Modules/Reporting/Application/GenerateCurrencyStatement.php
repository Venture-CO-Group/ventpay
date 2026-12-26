<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Reporting\Domain\Contracts\ReportExportJobs;
use App\Modules\Reporting\Domain\Statement\CurrencyStatement;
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
 * Generates one currency statement file (M7.11), on the accounting report's
 * rows and files: the row `report_exports` carries the period, the currency,
 * the format and the locale.
 *
 * SCALARS ONLY in the constructor (the queued-jobs contract test); the tenant
 * and the world travel because a worker has none bound, and every statement —
 * the file's too — runs inside `TenantContext::runFor()`.
 *
 * NEVER THE `payments` QUEUE: a statement over a big ledger must not delay
 * collecting money. The timeout stays below the Redis queue's `retry_after`,
 * as the accounting report's job does.
 */
final class GenerateCurrencyStatement implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $exportId,
        public readonly string $tenantId,
        public readonly Mode $mode,
    ) {
        $this->onQueue((string) Config::get('ventpay.reports.queue', 'default'));

        $this->timeout = self::timeoutSeconds();
    }

    /**
     * Below the Redis queue's `retry_after`. Also the yardstick for "is a queued
     * row still plausibly running": older than this (plus a margin) it is stuck.
     */
    public static function timeoutSeconds(): int
    {
        $retryAfter = (int) Config::get('queue.connections.redis.retry_after', 90);

        return max(10, min(300, $retryAfter - 15));
    }

    public function handle(
        TenantContext $tenants,
        ReportExportJobs $exports,
        CurrencyStatementRunner $runner,
        ReportFileWriter $files,
        CurrencyStatementDocumentBuilder $documents,
        Currencies $currencies,
    ): void {
        $tenants->runFor($this->tenantId, function () use ($exports, $runner, $files, $documents, $currencies): void {
            $disk = Storage::disk('local');

            foreach ($exports->pruneExpired(CarbonImmutable::now()) as $path) {
                $disk->delete($path);
            }

            $export = $exports->findForJob($this->exportId);

            // Gone, already done, or an accounting report's row (another job's): nothing to do.
            if ($export === null || $export->status !== 'queued' || $export->currency === null) {
                return;
            }

            $path = sprintf('reports/%s/%s/%s.%s', $this->tenantId, $this->mode->value, $export->id, $export->format->value);

            try {
                $bundle = $runner->runMonth($this->tenantId, $export->year, $export->month, $this->mode);
                // A currency with nothing booked is an honest empty statement, not an error.
                $statement = $bundle->forCurrency($export->currency) ?? new CurrencyStatement($currencies->get($export->currency), []);

                // TODO ventVault: the file lives on the local disk until ventVault does.
                $files->write($documents->build($bundle, $statement, $export->locale), $export->format, $path);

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
                Log::warning('A currency statement failed.', ['export_id' => $export->id, 'exception' => $e::class]);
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
        Log::warning('A currency statement job died.', ['export_id' => $this->exportId, 'exception' => $e::class]);

        app(TenantContext::class)->runFor($this->tenantId, function (): void {
            $exports = app(ReportExportJobs::class);
            $export = $exports->findForJob($this->exportId);

            if ($export !== null && $export->status === 'queued' && $export->currency !== null) {
                $exports->markFailed($export->id);
                Storage::disk('local')->delete(sprintf('reports/%s/%s/%s.%s', $this->tenantId, $this->mode->value, $export->id, $export->format->value));
            }
        }, $this->mode);
    }
}
