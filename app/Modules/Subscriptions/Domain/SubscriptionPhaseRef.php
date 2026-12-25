<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use Illuminate\Support\Carbon;

/**
 * Which plan version was in force for which stretch, and for how many.
 *
 * The quantity belongs here because proration multiplies by it: ten seats
 * moving from Pro to Business is ten times the credit and ten times the
 * charge, and a phase that only remembers the version prices one seat.
 */
final readonly class SubscriptionPhaseRef
{
    public function __construct(
        public string $planVersionId,
        public int $quantity,
        public Carbon $startedAt,
        public ?Carbon $endedAt = null,
        /**
         * Whether the period this phase began in was being invoiced.
         *
         * Decided when the phase is written, not read back from the
         * subscription's state later: a trial that upgrades owes no credit,
         * and a card failing next week must not erase a charge that was
         * already earned.
         */
        public bool $prorates = true,
        /**
         * The confirmed country this stretch's price was resolved for, pinned
         * when the phase opened (ADR 0008 6.), or null — the currency's price.
         *
         * Read by every consumer that prices the phase, and rewritten by none:
         * a customer's evidence moving never re-prices a running subscription.
         */
        public ?string $priceCountry = null,
    ) {}
}
