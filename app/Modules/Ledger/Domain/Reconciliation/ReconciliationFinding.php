<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Reconciliation;

use App\Modules\Platform\Domain\Money\Money;

final readonly class ReconciliationFinding
{
    public function __construct(
        public string $id,
        public ReconciliationItemType $type,
        public ?string $externalReference,
        public ?string $internalReference,
        /** The difference. Positive: the provider has more than we recorded. */
        public Money $difference,
    ) {}
}
