<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Export;

use App\Modules\Reporting\Domain\Accounting\Export\ReportCell;
use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Contracts\ReportWriter;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * One sheet per section; every sheet opens with the document's header lines —
 * the watermark first — so a sheet copied out of the workbook is still marked.
 * A forint amount is a number cell (an integer: exact); anything else is text.
 */
final class XlsxReportWriter implements ReportWriter
{
    public function write(ReportDocument $document, string $path): void
    {
        $writer = new Writer;
        $writer->openToFile($path);

        $bold = (new Style)->setFontBold();

        try {
            foreach ($document->sections as $index => $section) {
                $sheet = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName($this->sheetName($index, $section->title));

                // The mark is the FIRST row of every sheet, above even the title.
                if ($document->watermark !== null) {
                    $writer->addRow(Row::fromValues([self::defused($document->watermark)], $bold));
                }

                $writer->addRow(Row::fromValues([self::defused($document->title)], $bold));

                foreach ($document->headerLines as $line) {
                    if ($line === $document->watermark) {
                        continue;
                    }

                    $writer->addRow(Row::fromValues([self::defused($line)]));
                }

                $writer->addRow(Row::fromValues([]));
                $writer->addRow(Row::fromValues(array_map(self::defused(...), $section->columns), $bold));

                foreach ($section->rows as $row) {
                    $writer->addRow(new Row(array_map(
                        fn (ReportCell $cell): Cell => $cell->number !== null
                            ? Cell::fromValue($cell->number)
                            : Cell::fromValue(self::defused($cell->text)),
                        $row,
                    )));
                }
            }
        } finally {
            $writer->close();
        }
    }

    /** At most 31 characters, none of `[]:*?/\`, and unique by its position. */
    private function sheetName(int $index, string $title): string
    {
        $clean = trim((string) preg_replace('#[\[\]:*?/\\\\]#u', ' ', $title));

        return mb_substr(($index + 1).' '.$clean, 0, 31);
    }

    private static function defused(string $value): string
    {
        if ($value === '' || preg_match('/^-?\d+(\.\d+)?$/', $value) === 1) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
