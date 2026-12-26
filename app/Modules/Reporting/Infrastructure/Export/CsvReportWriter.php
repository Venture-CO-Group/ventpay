<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Export;

use App\Modules\Reporting\Domain\Accounting\Export\ReportCell;
use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Contracts\ReportWriter;
use RuntimeException;

/**
 * UTF-8 with a BOM and `;` as the separator: what a Hungarian Excel opens
 * without the import wizard. Amounts are plain integers or decimal strings,
 * no grouping, no currency symbol.
 */
final class CsvReportWriter implements ReportWriter
{
    private const BOM = "\xEF\xBB\xBF";

    public function write(ReportDocument $document, string $path): void
    {
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new RuntimeException('The report file could not be opened.');
        }

        try {
            fwrite($handle, self::BOM);
            $this->line($handle, [$document->title]);

            foreach ($document->headerLines as $line) {
                $this->line($handle, [$line]);
            }

            foreach ($document->sections as $section) {
                $this->line($handle, []);
                $this->line($handle, [$section->title]);
                $this->line($handle, $section->columns);

                foreach ($section->rows as $row) {
                    $this->line($handle, array_map(fn (ReportCell $cell): string => $cell->number !== null ? (string) $cell->number : $cell->text, $row), $row);
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @param  list<string>  $values
     * @param  list<ReportCell>|null  $cells  the cells the values came from: a number is never "defused"
     */
    private function line($handle, array $values, ?array $cells = null): void
    {
        $safe = [];

        foreach ($values as $index => $value) {
            $isNumber = $cells !== null && ($cells[$index]->number ?? null) !== null;
            $safe[] = $isNumber ? $value : self::defused($value);
        }

        // An empty escape character: PHP's default is deprecated and
        // non-standard, and the quote doubling RFC 4180 describes is enough.
        if (fputcsv($handle, $safe, ';', '"', '', "\r\n") === false) {
            throw new RuntimeException('The report file could not be written.');
        }
    }

    /**
     * A cell a spreadsheet would run as a formula (`=`, `+`, `-`, `@`, tab,
     * carriage return) gets a leading apostrophe — except a plain decimal
     * number, which is data (a negative amount starts with `-`).
     */
    private static function defused(string $value): string
    {
        if ($value === '' || preg_match('/^-?\d+(\.\d+)?$/', $value) === 1) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
