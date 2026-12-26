<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use Illuminate\Support\Carbon;

/**
 * What every output of the accounting report says about itself, on every
 * page and in every format: the period, the world it was read from, whether
 * the ledger is yet the book of record, and whether the month is closed.
 */
final readonly class ReportMeta
{
    /** Printed on every output while the ledger is not authoritative. */
    public const PROVISIONAL_MARK = 'IDEIGLENES / PROVISIONAL';

    public function __construct(
        public ReportPeriod $period,
        /** Live data only, unless the report was asked for the test world. */
        public bool $livemode,
        /** `LEDGER_AUTHORITATIVE` is off: every figure is a proposal. */
        public bool $provisional,
        public bool $periodClosed,
        public Carbon $generatedAt,
        public string $bookCurrency = 'HUF',
    ) {}

    public function watermark(): ?string
    {
        return $this->provisional ? self::PROVISIONAL_MARK : null;
    }
}
