<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * A final invoice that settled a deposit "after the appointment" (v1.35.0,
 * `settles_deposit`), as it stands with its corrections.
 *
 * Owner decision 2026-12-25 (HUMAN-QUEUE #155 (6)): after a settling final
 * invoice, a balance payment is a correction that INCREASES it, and a refund
 * (of the deposit or of such a balance) one that DECREASES it — or its storno,
 * by the V7b rule (`MerchantFiscalKind::forRefund`): full → storno, partial →
 * correction, never a storno once corrected.
 *
 * Every figure is a gross the documents state (no arithmetic beyond adding
 * stated amounts, so no rounding): what the final invoice states, plus what its
 * increasing corrections state, minus what its decreasing ones state. Which
 * corrections count is the caller's (only what has issued or will issue
 * without overtaking an increase — #181 review); `hasCorrections` says a
 * correction exists at all, so a storno never cancels a document a failed
 * correction may still be issued against.
 */
final readonly class SettledFinalInvoice
{
    public function __construct(
        public Money $stated,
        public Money $increased,
        public Money $decreased,
        /** A correction row exists in any state — a failed one may still issue, so no storno over it. */
        public bool $hasCorrections = false,
    ) {
        if ($increased->currency->code !== $stated->currency->code || $decreased->currency->code !== $stated->currency->code) {
            throw new InvalidArgumentException('A final invoice and its corrections are in one currency.');
        }

        if ($increased->isNegative() || $decreased->isNegative()) {
            throw new InvalidArgumentException('A correction states a positive amount; its direction is its kind.');
        }

        if ($this->total()->isNegative()) {
            throw new InvalidArgumentException('A final invoice cannot be corrected below zero.');
        }
    }

    public function total(): Money
    {
        return $this->stated->plus($this->increased)->minus($this->decreased);
    }

    public function corrected(): bool
    {
        return $this->hasCorrections || ! $this->increased->isZero() || ! $this->decreased->isZero();
    }

    /** Full → storno, partial → correction, and a correction once the invoice has been corrected. */
    public function kindForRefund(Money $refunded): MerchantFiscalKind
    {
        return MerchantFiscalKind::forRefund($this->total(), $refunded, $this->corrected());
    }
}
