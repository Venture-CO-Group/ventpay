<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * One line of the invoice the billing run will raise next (`NextInvoicePreview`).
 */
final readonly class NextInvoiceLine
{
    public function __construct(
        public LineKind $kind,
        public int $quantity,
        public Money $amount,
        public Carbon $periodStart,
        public Carbon $periodEnd,
    ) {}
}
