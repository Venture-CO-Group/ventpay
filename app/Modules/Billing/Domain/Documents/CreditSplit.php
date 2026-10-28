<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Money;

/**
 * Where a credit note goes: the claim it releases (1200) and the money it
 * owes back (2400) — read from what was PAID, not from the status
 * (HUMAN-QUEUE #63).
 *
 * What is still unpaid is released first; only the rest is money that
 * arrived and has to go back. So the receivable (total − paid − released)
 * never goes negative, and what is owed back never exceeds what was paid.
 *
 * CORRECT FOR ONE PAYMENT EVENT — full, or one part payment — at any point in
 * a sequence of credit notes. A second payment after money was already owed
 * back would have to net against that refund first; the day part payments
 * arrive, this and `DocumentRef::outstanding()` change together.
 */
final readonly class CreditSplit
{
    private function __construct(
        public Money $relief,
        public Money $refundDue,
    ) {}

    /**
     * From the claim that still STANDS (security review, 2026-10-28): total −
     * what was paid + what lost chargebacks took back − what earlier credit
     * notes already released. The same answer as `of()` while no dispute was
     * lost (an earlier refund-due credit only ever comes once that claim is
     * zero); after a lost dispute, the only correct one — a credit note then
     * relieves the re-opened claim first and owes back only what is beyond it.
     */
    public static function ofStandingClaim(Money $amount, Money $standingClaim): self
    {
        $relief = Money::of(max(0, min($amount->amountMinor, $standingClaim->amountMinor)), $amount->currency);

        return new self($relief, $amount->minus($relief));
    }

    public static function of(Money $amount, Money $total, Money $creditedSoFar, Money $paid): self
    {
        $unpaid = $total->amountMinor - $creditedSoFar->amountMinor - $paid->amountMinor;
        $relief = Money::of(max(0, min($amount->amountMinor, $unpaid)), $amount->currency);

        return new self($relief, $amount->minus($relief));
    }
}
