<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Contracts\ReportWriter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Puts a rendered report on the local disk, owner-only.
 *
 * TODO ventVault: the family's file storage is the right home (and its
 * signed, expiring link the download); until it lives, the app's private disk
 * holds the file and the download route checks who is asking.
 */
final readonly class ReportFileWriter
{
    /**
     * @param  array<string, ReportWriter>  $writers  by format value
     */
    public function __construct(private array $writers) {}

    public function write(ReportDocument $document, ReportFormat $format, string $relativePath): void
    {
        $writer = $this->writers[$format->value] ?? throw new RuntimeException("No writer for {$format->value}.");
        $disk = Storage::disk('local');
        $absolute = $disk->path($relativePath);
        $directory = dirname($absolute);

        // The file holds revenue and customer-document ids: owner-only,
        // whatever the umask of the worker says.
        $previous = umask(0o077);

        try {
            is_dir($directory) || mkdir($directory, 0o700, true);
            chmod($directory, 0o700);
        } finally {
            umask($previous);
        }

        try {
            $writer->write($document, $absolute);
            chmod($absolute, 0o600);
        } catch (Throwable $e) {
            $disk->delete($relativePath);

            throw $e;
        }
    }
}
