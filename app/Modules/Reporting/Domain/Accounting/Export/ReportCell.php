<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting\Export;

/**
 * One cell of a rendered report: the text every format can print, and — only
 * for a whole-number amount (forint, exponent 0) — the integer a spreadsheet
 * may store as a number. A foreign-currency amount is text: a float cell
 * would round a minor unit, and there is no float in money anywhere here.
 */
final readonly class ReportCell
{
    public function __construct(
        public string $text,
        public ?int $number = null,
    ) {}
}
