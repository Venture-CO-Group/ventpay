<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * One account's balance in one currency, as of a refresh.
 *
 * `refreshedAt` is part of the value, not metadata: this comes from a
 * materialized snapshot, so a caller that shows the number without its age is
 * presenting a stale figure as a current one.
 */
final readonly class AccountBalance
{
    public function __construct(
        public string $accountCode,
        /** Debit minus credit, in the account's own currency. */
        public Money $balance,
        /** The same balance in forint, which is the column Hungarian bookkeeping reads. */
        public Money $hufBalance,
        public Money $debits,
        public Money $credits,
        public int $lineCount,
        public Carbon $refreshedAt,
    ) {}
}
