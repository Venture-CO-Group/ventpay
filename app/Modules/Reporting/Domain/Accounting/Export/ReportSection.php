<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting\Export;

final readonly class ReportSection
{
    /**
     * @param  list<string>  $columns
     * @param  list<list<ReportCell>>  $rows
     */
    public function __construct(
        public string $title,
        public array $columns,
        public array $rows,
    ) {}
}
