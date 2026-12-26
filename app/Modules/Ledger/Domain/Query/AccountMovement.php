<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Query;

/**
 * What one account moved over a window, in forints, as credits less debits
 * (M7.10): a line of a report that is not a posting of a document.
 */
final readonly class AccountMovement
{
    public function __construct(
        public string $account,
        public string $name,
        public int $hufMinor,
    ) {}
}
