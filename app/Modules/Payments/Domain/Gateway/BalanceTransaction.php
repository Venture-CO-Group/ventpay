<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * One movement on the provider's own books (specifikáció 14.5).
 *
 * Not a payment and not a refund: the provider's record of money entering or
 * leaving its balance, which is the thing a reconciliation compares against.
 * A charge and its fee are one movement here — gross in, fee out, net kept —
 * and reading only the gross is how a month reconciles to within exactly the
 * provider's commission.
 *
 * Every figure is Money. The provider reports an exchange rate as a decimal
 * fraction, and nothing in this system multiplies by it: where the currencies
 * differ, the difference is reported as two integer amounts rather than
 * recomputed from a rate we did not agree to.
 */
final readonly class BalanceTransaction
{
    public function __construct(
        /** The provider's own id for the movement. */
        public string $reference,
        /** What it is about — a payment intent, a refund, a dispute. */
        public ?string $sourceReference,
        public BalanceTransactionType $type,
        /** What the customer was charged, before the provider's cut. */
        public Money $gross,
        /** The provider's cut, as a positive amount. */
        public Money $fee,
        /** What reached the balance: gross minus fee. */
        public Money $net,
        public Carbon $occurredAt,
        /**
         * The currency the customer was charged in, when it differs from the
         * one the balance is kept in. Null when they are the same.
         */
        public ?Money $presented = null,
    ) {}

    public function isForeign(): bool
    {
        return $this->presented !== null
            && $this->presented->currency->code !== $this->gross->currency->code;
    }
}
