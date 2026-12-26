<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use App\Modules\Platform\Domain\Money\Money;

/**
 * Revenue the ledger booked that is NOT the base of any output VAT — realised
 * exchange gain (4800), other income (4900): shown beside the VAT breakdown on
 * its own line, never inside it.
 */
final readonly class NonVatRevenueLine
{
    /** Revenue booked out of a voucher whose VAT was already paid at the sale (consumed tokens). */
    public const ADVANCE_TAXED = 'advance_taxed';

    public const OTHER = 'other';

    public function __construct(
        public string $account,
        public string $name,
        public Money $amount,
        public string $kind = self::OTHER,
    ) {}
}
