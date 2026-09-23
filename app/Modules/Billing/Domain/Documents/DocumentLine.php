<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * One printed line of a billing document.
 *
 * The amounts are what was frozen on the line, never recomputed from
 * quantity × unit: a proration line's unit amount is a rounded figure, and
 * multiplying it back would disagree with the total the customer was sent.
 */
final readonly class DocumentLine
{
    public function __construct(
        public int $lineNumber,
        public LineKind $kind,
        public int $quantity,
        public Money $unitAmount,
        public Money $amount,
        public Money $taxAmount,
        public Carbon $periodStart,
        public Carbon $periodEnd,
    ) {}
}
