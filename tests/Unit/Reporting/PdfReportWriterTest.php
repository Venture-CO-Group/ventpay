<?php

declare(strict_types=1);

use App\Modules\Reporting\Domain\Accounting\Export\ReportCell;
use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Accounting\Export\ReportSection;
use App\Modules\Reporting\Infrastructure\Export\PdfReportWriter;

/**
 * A kézzel írt PDF-író: nincs függőség (a LGPL-es PDF-könyvtárakat a licenc-kapu
 * kizárja), ezért a SZERKEZETET mérjük — xref-offsetek, oldalszám, jelzés
 * minden oldalon, kódolás — nem azt, hogy "megnyílt valahol".
 */
function pdf_document(int $rows, ?string $watermark = 'IDEIGLENES / PROVISIONAL', string $name = 'Fizetendő ÁFA (űrlap)'): ReportDocument
{
    $body = [];
    for ($i = 1; $i <= $rows; $i++) {
        $body[] = [new ReportCell((string) $i), new ReportCell($name.' (a\\b)'), new ReportCell('12700', 12_700)];
    }

    return new ReportDocument(
        title: 'Könyvelési riport 2026-05',
        headerLines: array_values(array_filter([$watermark, 'ÉLŐ / LIVE'])),
        sections: [new ReportSection('Főkönyvi kivonat', ['Szám', 'Név', 'Összeg'], $body)],
        watermark: $watermark,
    );
}

function pdf_write(ReportDocument $document): string
{
    $path = tempnam(sys_get_temp_dir(), 'pdf');
    (new PdfReportWriter)->write($document, $path);
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $bytes;
}

it('az xref minden bejegyzése a megfelelő objektumra mutat, és a startxref az xref-re', function () {
    $pdf = pdf_write(pdf_document(5));

    preg_match('/startxref\n(\d+)\n%%EOF\s*$/', $pdf, $start);
    expect(substr($pdf, (int) $start[1], 4))->toBe('xref');

    preg_match('/xref\n0 (\d+)\n/', $pdf, $count);
    preg_match_all('/(\d{10}) (\d{5}) ([nf]) \n/', $pdf, $entries, PREG_SET_ORDER);

    expect(count($entries))->toBe((int) $count[1]);

    foreach ($entries as $number => $entry) {
        if ($entry[3] === 'n') {
            expect(substr($pdf, (int) $entry[1], strlen("{$number} 0 obj")))->toBe("{$number} 0 obj");
        }
    }
});

it('sok sor több oldalra törik, és a jelzés minden oldalon ott van', function () {
    $pdf = pdf_write(pdf_document(400));
    $pages = preg_match_all('#/Type /Page\b#', $pdf);

    expect($pages)->toBeGreaterThan(2)
        ->and(substr_count($pdf, 'IDEIGLENES / PROVISIONAL'))->toBeGreaterThanOrEqual($pages)
        ->and(preg_match('#/Type /Pages /Count (\d+)#', $pdf, $m))->toBe(1)
        ->and((int) $m[1])->toBe($pages);
});

it('jelzés nélküli dokumentumban nincs jelzés', function () {
    expect(pdf_write(pdf_document(3, watermark: null)))->not->toContain('IDEIGLENES');
});

it('a magyar betűk a WinAnsi-ban elérhető alakot kapják, a zárójel és a visszaper pedig escape-elve van', function () {
    $pdf = pdf_write(pdf_document(1));

    // Á = 0xC1, ő → õ = 0xF5, ű → û = 0xFB (the Latin-1 letters Hungarian print has always used).
    expect($pdf)->toContain("Fizetend\xF5 \xC1FA \\(\xFBrlap\\) \\(a\\\\b\\)")
        ->and($pdf)->toContain('/Encoding /WinAnsiEncoding');
});

it('a nem leképezhető karakter kérdőjel, nem hiba', function () {
    $pdf = pdf_write(pdf_document(1, name: 'Ügyfél 日本'));

    expect($pdf)->toContain("\xDCgyf\xE9l ??");
});
