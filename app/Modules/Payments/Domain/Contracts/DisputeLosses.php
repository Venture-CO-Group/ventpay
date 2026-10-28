<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

/**
 * What lost disputes took back from a billing document's payments
 * (HUMAN-QUEUE #87; owner decision D8, 2026-10-28).
 *
 * A lost chargeback re-opens the claim (golden fixture 07: 1200 D / 1100 C):
 * the money went back to the customer through their bank, not through us. A
 * credit note issued afterwards must therefore relieve that claim, and never
 * book a refund (2400) for money that has already gone.
 */
interface DisputeLosses
{
    /** Minor units of the document's currency, lost to chargebacks on its payments; 0 when none. */
    public function lostOn(string $billingDocumentId): int;
}
