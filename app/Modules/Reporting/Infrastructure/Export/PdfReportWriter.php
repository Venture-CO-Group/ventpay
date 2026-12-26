<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Export;

use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Contracts\ReportWriter;
use RuntimeException;

/**
 * A minimal, dependency-free PDF 1.4 writer: A4 landscape, the core Helvetica
 * fonts, a table per section, the document's header block and — while it has
 * a watermark — the mark on EVERY page, in the header and across the page.
 *
 * Why not a library: the PDF libraries of the PHP ecosystem are LGPL/GPL, and
 * the licence gate (scripts/license-check.php) allows permissive licences
 * only. The core fonts need no embedding, and the page content is plain text
 * lines — so the writer is small, deterministic and testable byte for byte.
 *
 * KNOWN LIMIT: the core fonts have no double-acute letters. ő and ű print as
 * õ and û (the Latin-1 letters Hungarian print has always used for them);
 * characters outside WinAnsi print as `?`. The CSV and XLSX carry the exact
 * text. An embedded TrueType font would lift this (HUMAN-QUEUE).
 */
final class PdfReportWriter implements ReportWriter
{
    // Every length is an INTEGER number of hundredths of a point: the layout
    // is integer arithmetic, like the money it prints.
    private const WIDTH = 84_200;

    private const HEIGHT = 59_500;

    private const MARGIN = 3_600;

    private const FONT = 800;

    private const LEADING = 1_100;

    /** The average Helvetica glyph at 8 pt; a digit is exactly this wide. */
    private const CHAR = 445;

    public function write(ReportDocument $document, string $path): void
    {
        $pages = $this->layout($document);

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $next = 5;

        foreach ($pages as $stream) {
            $page = $next++;
            $content = $next++;
            $kids[] = "{$page} 0 R";
            $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$content} 0 R >>";
            $objects[$content] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
        }

        $objects[2] = '<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ', $kids).'] >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        ksort($objects);

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($out);
            $out .= "{$number} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($out);
        $out .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        $out .= 'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        if (file_put_contents($path, $out) === false) {
            throw new RuntimeException('The report file could not be written.');
        }
    }

    /**
     * @return list<string> one content stream per page
     */
    private function layout(ReportDocument $document): array
    {
        /** @var list<string> $pages */
        $pages = [];
        $y = 0;

        $open = function () use (&$pages, &$y, $document): void {
            $stream = $this->watermarkStream($document);
            $y = self::HEIGHT - self::MARGIN;
            $stream .= $this->text(self::MARGIN, $y, $document->title, bold: true, size: 1_200);
            $y -= 1_600;

            foreach ($document->headerLines as $line) {
                $stream .= $this->text(self::MARGIN, $y, $line);
                $y -= self::LEADING;
            }

            $y -= 600;
            $pages[] = $stream;
        };

        $open();

        foreach ($document->sections as $section) {
            $widths = $this->widths($section->columns, $section->rows);

            $header = function () use (&$pages, &$y, $section, $widths): void {
                $last = count($pages) - 1;
                $pages[$last] .= $this->text(self::MARGIN, $y, $section->title, bold: true, size: 900);
                $y -= self::LEADING + 200;
                $pages[$last] .= $this->row($y, $section->columns, $widths, bold: true, numeric: array_fill(0, count($section->columns), false));
                $y -= self::LEADING;
            };

            // A section does not start on the last few lines of a page.
            if ($y < self::MARGIN + 4 * self::LEADING) {
                $open();
            }

            $header();

            foreach ($section->rows as $row) {
                if ($y < self::MARGIN + self::LEADING) {
                    $open();
                    $header();
                }

                $pages[count($pages) - 1] .= $this->row(
                    $y,
                    array_map(fn ($cell): string => $cell->text, $row),
                    $widths,
                    bold: false,
                    numeric: array_map(fn ($cell): bool => $cell->number !== null || preg_match('/^-?\d+(\.\d+)?$/', $cell->text) === 1, $row),
                );
                $y -= self::LEADING;
            }

            $y -= 800;
        }

        return $pages;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<object{text: string}>>  $rows
     * @return list<int>
     */
    private function widths(array $columns, array $rows): array
    {
        $chars = array_map(fn (string $c): int => mb_strlen($c), $columns);

        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $chars[$i] = max($chars[$i] ?? 0, mb_strlen($cell->text));
            }
        }

        $widths = array_map(fn (int $n): int => min(max($n, 4), 48) * self::CHAR + 800, $chars);
        $usable = self::WIDTH - 2 * self::MARGIN;
        $total = array_sum($widths);

        return $total > $usable ? array_map(fn (int $w): int => intdiv($w * $usable, $total), $widths) : $widths;
    }

    /**
     * @param  list<string>  $cells
     * @param  list<int>  $widths
     * @param  list<bool>  $numeric
     */
    private function row(int $y, array $cells, array $widths, bool $bold, array $numeric): string
    {
        $stream = '';
        $x = self::MARGIN;

        foreach ($cells as $i => $text) {
            $width = $widths[$i] ?? 6_000;
            $capacity = max(1, intdiv($width - 600, self::CHAR));
            $shown = mb_strlen($text) > $capacity ? mb_substr($text, 0, max(1, $capacity - 1)).'~' : $text;

            $at = ($numeric[$i] ?? false) ? $x + $width - 400 - mb_strlen($shown) * self::CHAR : $x + 200;
            $stream .= $this->text($at, $y, $shown, bold: $bold);
            $x += $width;
        }

        return $stream;
    }

    private function text(int $x, int $y, string $text, bool $bold = false, int $size = self::FONT): string
    {
        return sprintf("BT /%s %s Tf %s %s Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $this->n($size), $this->n($x), $this->n($y), $this->encode($text));
    }

    private function watermarkStream(ReportDocument $document): string
    {
        if ($document->watermark === null) {
            return '';
        }

        // Light grey, 30 degrees, across the page: legible under the table, and
        // present in the page's own content — not an annotation a viewer may hide.
        return sprintf(
            "q 0.88 g BT /F2 56 Tf 0.866 0.5 -0.5 0.866 150 120 Tm (%s) Tj ET Q\n",
            $this->encode($document->watermark),
        );
    }

    /** UTF-8 to WinAnsi bytes, escaped for a PDF string. */
    private function encode(string $text): string
    {
        $text = strtr($text, ['ő' => 'õ', 'Ő' => 'Õ', 'ű' => 'û', 'Ű' => 'Û']);
        $bytes = (string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        $bytes = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $bytes);

        return strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    /** Hundredths as a PDF number with at most two places. */
    private function n(int $hundredths): string
    {
        $sign = $hundredths < 0 ? '-' : '';
        $hundredths = abs($hundredths);
        $fraction = rtrim(str_pad((string) ($hundredths % 100), 2, '0', STR_PAD_LEFT), '0');

        return $sign.intdiv($hundredths, 100).($fraction === '' ? '' : '.'.$fraction);
    }
}
