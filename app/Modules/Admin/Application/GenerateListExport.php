<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Domain\Contracts\AdminExports;
use App\Modules\Admin\Domain\ListCriteria;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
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
 * Writes a large list export to a file (UI v2 U5).
 *
 * SCALARS ONLY in the constructor (the queued-jobs contract test): the row
 * `admin_exports` carries the list, the filters and the locale, so nothing
 * about the question sits in Redis. The tenant and the world travel because
 * a worker has none bound, and every statement — the file's too — runs
 * inside `TenantContext::runFor()`.
 *
 * THE FILE IS ON THE LOCAL DISK. TODO ventVault: the family's file storage
 * is the right home for it (and the signed, expiring link its job); until it
 * lives, the app's own private disk holds the file and the download route
 * checks who is asking. The file is deleted when its row expires — each run
 * of this job sweeps its own tenant's expired ones first, and `ventpay:prune-kernel`
 * sweeps every tenant's (a tenant that stopped exporting is not left holding its
 * last file).
 */
final class GenerateListExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $exportId,
        public readonly string $tenantId,
        public readonly Mode $mode,
    ) {
        $this->onQueue((string) Config::get('ventpay.lists.export.queue', 'default'));
    }

    public function handle(TenantContext $tenants, AdminExports $exports, ListExporter $exporter): void
    {
        $tenants->runFor($this->tenantId, function () use ($exports, $exporter): void {
            $disk = Storage::disk('local');

            foreach ($exports->pruneExpired(CarbonImmutable::now()) as $path) {
                $disk->delete($path);
            }

            $export = $exports->findForJob($this->exportId);

            // Gone, or already done: a redelivered message changes nothing.
            if ($export === null || $export->status !== 'queued') {
                return;
            }

            $path = "exports/{$this->tenantId}/{$export->id}.csv";
            // The file holds names and e-mail addresses: owner-only, whatever
            // the umask of the worker says. The directory is made 0700 and an
            // existing one is tightened, the file is born 0600.
            $directory = $disk->path("exports/{$this->tenantId}");
            $previous = umask(0o077);

            try {
                is_dir($directory) || mkdir($directory, 0o700, true);
                chmod($directory, 0o700);
                $handle = fopen($disk->path($path), 'wb');
                $handle === false || chmod($disk->path($path), 0o600);
            } finally {
                umask($previous);
            }

            if ($handle === false) {
                $exports->markFailed($export->id);

                return;
            }

            try {
                $rows = 0;
                fwrite($handle, CsvWriter::BOM.CsvWriter::line($exporter->header($export->kind)));

                foreach ($exporter->rows(ListCriteria::from($export->kind, $export->params), $export->locale) as $row) {
                    fwrite($handle, CsvWriter::line($row));
                    $rows++;
                }

                fclose($handle);
                $exports->markReady(
                    $export->id,
                    $path,
                    $rows,
                    CarbonImmutable::now()->addHours((int) Config::get('ventpay.lists.export.file_hours', 24)),
                );
            } catch (Throwable $e) {
                // The class, never the message: a message can carry a bound value.
                Log::warning('A list export failed.', ['export_id' => $export->id, 'exception' => $e::class]);
                is_resource($handle) && fclose($handle);
                $disk->delete($path);
                $exports->markFailed($export->id);
            }
        }, $this->mode);
    }
}
