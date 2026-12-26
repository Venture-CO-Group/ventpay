<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Query;

/**
 * What one account moved over a window, in forints, as credits less debits
 * (M7.10): a line of a report that is not a posting of a document.
 */
final readonly class AccountMovement
{
    /** Revenue whose VAT was already paid when the customer bought the voucher (token consumption). */
    public const ADVANCE_TAXED = 'advance_taxed';

    public const OTHER = 'other';

    public function __construct(
        public string $account,
        public string $name,
        public int $hufMinor,
        public string $kind = self::OTHER,
    ) {}
}
