<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * What the provider says a dispute is, right now (HUMAN-QUEUE #28).
 *
 * The answer to the question a dispute webhook is only the reason for. The
 * two moments are the provider's own MONEY MOVEMENTS, not the dispute's
 * lifecycle dates (HUMAN-QUEUE #35): the reconciliation windows on the
 * provider's ledger, and a dispute withdraws money on one day and — if won —
 * reinstates it on another. A dispute that moved no money (an inquiry) has
 * neither, and is recorded without being a movement.
 *
 * `$reason` is never the provider's own word (HUMAN-QUEUE #92 a): the
 * adapter maps it before building this, through its own
 * `*DisputeReasonMapper`, and never null — `DisputeReason::Other` says
 * "the provider sent no reason, or one this mapper has no reading for" so a
 * caller never has to ask whether an absent reason and an unmapped one are
 * the same fact.
 */
final readonly class DisputeResult
{
    public function __construct(
        public string $reference,
        /** The provider's reference for the disputed payment. */
        public string $paymentReference,
        public DisputeState $state,
        public Money $amount,
        public DisputeReason $reason,
        public ?Carbon $respondBy,
        /** When the provider took the money, if it has. */
        public ?Carbon $withdrawnAt,
        /** When the provider gave it back, if it has. */
        public ?Carbon $reinstatedAt,
        /**
         * The chargeback fee, on the same movement `$withdrawnAt` is read
         * from (HUMAN-QUEUE #96 c). Null when the money has not moved yet, or
         * the adapter has no `payout_reporting` — the same absence that
         * leaves `PaymentIntentResult::$fee` null.
         */
        public ?Money $fee = null,
    ) {}
}
