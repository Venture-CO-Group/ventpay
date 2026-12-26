<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting\Export;

/**
 * The report as the three writers print it: one model, so CSV, XLSX and PDF
 * cannot drift apart. `headerLines` open every output (and every sheet, and
 * every page); the watermark, when there is one, is the first of them.
 */
final readonly class ReportDocument
{
    /**
     * @param  list<string>  $headerLines
     * @param  list<ReportSection>  $sections
     */
    public function __construct(
        public string $title,
        public array $headerLines,
        public array $sections,
        public ?string $watermark,
    ) {}
}
