<?php

declare(strict_types=1);

use App\Modules\Reporting\Domain\Accounting\Export\ReportCell;
use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Accounting\Export\ReportSection;
use App\Modules\Reporting\Infrastructure\Export\CsvReportWriter;
use App\Modules\Reporting\Infrastructure\Export\XlsxReportWriter;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * M7.10 (security): text that a spreadsheet would run as a formula is
 * defused — in the data cells AND in the titles and headers, which can carry a
 * customer-controlled word too. A plain negative number stays a number.
 */
const INJECTIONS = ['=HYPERLINK("http://rossz.example","katt")', '@SUM(A1:A9)', '+1', '-1+1'];

function injection_document(): ReportDocument
{
    $cells = array_map(fn (string $v): ReportCell => new ReportCell($v), INJECTIONS);
    $cells[] = new ReportCell('-150');
    $cells[] = new ReportCell('-150', -150);
    $cells[] = new ReportCell('-12.50');

    return new ReportDocument(
        title: '=CMD|title',
        headerLines: ['+header', 'Plain header'],
        sections: [new ReportSection('@section', ['=col1', '-col2'], [$cells])],
        watermark: null,
    );
}

it('a CSV minden képletszerű szöveget aposztróffal véd, a negatív szám szám marad', function () {
    $path = tempnam(sys_get_temp_dir(), 'csv');
    (new CsvReportWriter)->write(injection_document(), $path);
    $csv = (string) file_get_contents($path);
    unlink($path);

    expect($csv)->toContain("'=HYPERLINK")
        ->and($csv)->toContain("'@SUM")
        ->and($csv)->toContain("'+1")
        ->and($csv)->toContain("'-1+1")
        ->and($csv)->toContain("'=CMD|title")
        ->and($csv)->toContain("'+header")
        ->and($csv)->toContain("'=col1")
        ->and($csv)->toContain("'-col2")
        ->and($csv)->toContain(';-150;-150;-12.50')
        ->and($csv)->not->toContain("'-150")
        ->and($csv)->not->toContain("'-12.50");
});

it('az XLSX adatcellái, címe, fejlécei és oszlopnevei is védettek, a negatív szám szám marad', function () {
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    (new XlsxReportWriter)->write(injection_document(), $path);

    $reader = new XlsxReader;
    $reader->open($path);

    $values = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->toArray() as $value) {
                $values[] = $value;
            }
        }
    }
    $reader->close();
    unlink($path);

    $texts = array_filter($values, 'is_string');

    // No string cell may start with a formula character.
    foreach ($texts as $text) {
        if ($text === '-150' || $text === '-12.50') {
            continue;
        }
        expect($text === '' || ! in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true))->toBeTrue("formula-like cell: {$text}");
    }

    expect($texts)->toContain("'=HYPERLINK(\"http://rossz.example\",\"katt\")")
        ->toContain("'=CMD|title")
        ->toContain("'+header")
        ->toContain("'=col1")
        ->toContain("'-col2")
        ->and($values)->toContain(-150);
});
