<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * What the billing run will raise for a subscription next — read-only.
 *
 * Produced by `BillingRun::previewNext()`, which runs the run's OWN line
 * builders and tax step and writes nothing; there is no second calculator
 * behind it. When the Tax module cannot decide, `taxReviewReason` says why and
 * `tax` is zero — the same draft the run would raise, not a guess.
 */
final readonly class NextInvoicePreview
{
    /**
     * @param  list<NextInvoiceLine>  $lines
     */
    public function __construct(
        public string $subscriptionId,
        public Carbon $periodStart,
        public Carbon $periodEnd,
        /** Billed at the period's start (true) or at its end (false). */
        public bool $inAdvance,
        /** About when the run raises it. */
        public Carbon $raisedAt,
        public Money $subtotal,
        public Money $tax,
        public Money $total,
        public ?string $taxReviewReason,
        public array $lines,
    ) {}
}
