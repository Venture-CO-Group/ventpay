<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Proration;

use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * One side of a mid-period change.
 *
 * `taxPointAt` is the date whose tax rate applies to this line, and it differs
 * between the two: the credit reverses a transaction that happened when the
 * period began, so it carries that day's rate; the charge is happening now.
 * Specifikáció 9.2 states this as a rule, and getting it wrong means a credit
 * note that does not reverse what it is reversing — visible at the first VAT
 * rate change, and wrong in the customer's favour or against them depending on
 * the direction.
 *
 * The rate itself arrives with the Tax module in M3. What is decided here is
 * which day it will be looked up for.
 */
final readonly class ProrationLine
{
    public function __construct(
        public ProrationLineKind $kind,
        /** Negative for a credit, positive for a charge — never a net figure. */
        public Money $amount,
        public int $days,
        public Carbon $proratedAt,
        public Carbon $taxPointAt,
        // Spec 10.3: every line carries the period it belongs to. Without it
        // the billing run cannot tell which document a line is for, and 9.2
        // requires the two sides to name the same period.
        public Carbon $periodStart,
        public Carbon $periodEnd,
        public int $quantity = 1,
        public ?string $planVersionId = null,
        /** Whether `amount` is a GROSS price (M7.4): the tax is extracted from it on the document, not added. */
        public TaxBehavior $taxBehavior = TaxBehavior::Exclusive,
    ) {}
}
