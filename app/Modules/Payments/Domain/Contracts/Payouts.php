<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Payout\ScheduledPayout;

/**
 * What ventPay owes its tenants, in facilitator mode (specifikáció 2.3, 23.3).
 *
 * The contract exists before the capability so that v2 is a switch rather than
 * a migration — and so that everything above it is written against a shape that
 * will not move. The Null implementation REFUSES rather than answering emptily,
 * which is the one design decision in this file worth defending: "nothing to
 * pay out" and "this system does not pay out" are different answers, and a
 * screen wired to the first while the second is true shows a merchant a zero
 * that is not theirs.
 */
interface Payouts
{
    /**
     * What is owed and ready to leave.
     *
     * @return list<ScheduledPayout>
     */
    public function due(): array;

    /**
     * Records that an amount is owed to this tenant in this currency.
     *
     * The amount is not a parameter: what is owed is derived from the ledger,
     * not stated by a caller. A payout whose amount somebody passed in is a
     * payout that can disagree with the books.
     */
    public function schedule(string $tenantId, string $currency): ScheduledPayout;
}
