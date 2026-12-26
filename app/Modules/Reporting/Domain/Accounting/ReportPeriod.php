<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * An accounting month, as the tenant's calendar draws it.
 *
 * The month is the unit because the close is (`accounting_periods`): a report
 * for "May" is the report a close of May would freeze. The window is handed to
 * the readers as UTC instants, `[from, to)`.
 */
final readonly class ReportPeriod
{
    private const FIRST_YEAR = 2000;

    private const LAST_YEAR = 2999;

    public Carbon $from;

    public Carbon $to;

    public function __construct(
        public int $year,
        public int $month,
        public string $timezone,
    ) {
        if ($month < 1 || $month > 12 || $year < self::FIRST_YEAR || $year > self::LAST_YEAR) {
            throw new InvalidArgumentException("There is no accounting month {$year}-{$month}.");
        }

        $start = Carbon::create($year, $month, 1, 0, 0, 0, $timezone);

        $this->from = $start->copy()->utc();
        $this->to = $start->copy()->addMonth()->utc();
    }

    /**
     * `2026-05`, or null for anything that is not a month label.
     */
    public static function parse(string $label, string $timezone): ?self
    {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $label, $m) !== 1) {
            return null;
        }

        // A label with a year the constructor refuses is not a month: null, not an exception.
        if ((int) $m[1] < self::FIRST_YEAR || (int) $m[1] > self::LAST_YEAR) {
            return null;
        }

        return new self((int) $m[1], (int) $m[2], $timezone);
    }

    public function label(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }

    /** Whether the month has run its course — only then is a close possible. */
    public function hasEnded(): bool
    {
        return ! $this->to->isFuture();
    }
}
