<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use App\Modules\Platform\Domain\Money\Money;

final readonly class TrialBalanceRow
{
    public function __construct(
        public string $account,
        public string $name,
        public string $type,
        /** The period's debit movement, in forint. */
        public Money $debit,
        public Money $credit,
    ) {}
}
