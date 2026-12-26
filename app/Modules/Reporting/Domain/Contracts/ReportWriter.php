<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Contracts;

use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;

/** Renders a report document into one file format. */
interface ReportWriter
{
    /**
     * @param  string  $path  absolute path of the file to write
     */
    public function write(ReportDocument $document, string $path): void;
}
