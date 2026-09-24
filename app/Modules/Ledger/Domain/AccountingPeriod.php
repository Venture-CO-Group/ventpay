<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use Illuminate\Support\Carbon;

/**
 * A closed month, and whether it was reopened — by whom and when is on the
 * row (HUMAN-QUEUE #33).
 */
final readonly class AccountingPeriod
{
    public function __construct(
        public string $id,
        public int $year,
        public int $month,
        public Carbon $closedAt,
        public string $closedBy,
        public ?Carbon $reopenedAt,
        public ?string $reopenedBy = null,
        public ?string $reopenReason = null,
    ) {}
}
