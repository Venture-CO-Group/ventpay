<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

use App\Modules\Ledger\Domain\Reconciliation\MonthReconciliation;
use App\Modules\Platform\Domain\Money\Money;

/**
 * The provider's fees and the reconciliation of the month, from what is
 * already stored: the ledger's fee accounts and the reconciliation runs.
 *
 * PAYOUTS ARE NOT AVAILABLE, and the report says so instead of showing a
 * figure: ventPay records no payout (`Payouts` is the facilitator mode's
 * contract and the Null implementation refuses; the bank account 1300 is
 * inactive and nothing books to it). A zero here would read as "nothing was
 * paid out", which is not known (HUMAN-QUEUE).
 */
final readonly class PspReconciliationReport
{
    public const PAYOUT_NOT_AVAILABLE = 'not_available';

    public function __construct(
        /** Net provider fees booked in the period (account 5100), in forint. */
        public Money $pspFees,
        /** Net chargeback fees booked in the period (account 5200), in forint. */
        public Money $chargebackFees,
        public MonthReconciliation $reconciliation,
        public string $payoutStatus = self::PAYOUT_NOT_AVAILABLE,
    ) {}
}
