<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * A journal entry as the screens that explain a figure see it: how much, when,
 * and — for a foreign-currency entry — which quotation the forint column was
 * computed at. Never the lines, never an account.
 */
final readonly class SourcedEntry
{
    public function __construct(
        /** The entry's own total, in the entry's currency. */
        public Money $total,
        public Carbon $occurredAt,
        /** The stored quotation the entry cites; null for a book-currency entry. */
        public ?string $fxRateId,
        /** The day whose quotation applied — not always the day it was posted. */
        public ?string $fxQuoteDate,
    ) {}
}
