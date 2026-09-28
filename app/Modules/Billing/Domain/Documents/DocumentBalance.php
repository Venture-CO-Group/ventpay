<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Money;

/**
 * Where a billing document leaves the customer and us, AS A PERSON READS IT.
 *
 * NOT `outstanding()`, and the difference was a blocker. `outstanding()` is
 * `total − credited` in every status — the figure the write-off and payment
 * payloads are built on, and it must keep meaning that. The admin list showed
 * it as "Outstanding" regardless of status, so every paid, void and
 * written-off document stood at its full total, and a document credited
 * AFTER payment showed a debt exactly where the customer was owed money back.
 *
 * So the balance is read per status, here, in the Billing domain that owns
 * the statuses — not in a controller that would have to know them:
 *
 *   draft          owed null — not a claim yet; its amounts can still move
 *   open           owed = outstanding()
 *   paid           owed 0
 *   void           owed 0 — there never was a debt
 *   credited       owed 0 — credit notes ended the claim before payment
 *   uncollectible  owed NULL, not 0: a claim whose tax has not been reversed
 *                  is still a claim (HUMAN-QUEUE #1/b), and the ledger's
 *                  1200 is not zero — "owed 0" disagreed with it. Instead:
 *                  writtenOff = the net written off, and the tax still on
 *                  the receivable until the VAT reversal.
 *
 * `creditedAfterPayment` comes from the credit rows' own split
 * (`refund_due_minor`), not from `credited`: a credit issued BEFORE payment
 * reduced the claim and was never a refund.
 *
 * AND IT IS A FACT, NOT A TO-DO. The first name was `refundDue`, shown in the
 * warning colour as "to refund". A refund executed through Payments is not
 * linked to the credit row, so the figure would have stood as "to refund"
 * forever — and a second person reading it pays the customer twice. What the
 * system knows is that this much was credited after payment; whether it went
 * back out, the payments screen shows.
 */
final readonly class DocumentBalance
{
    private function __construct(
        /** What the customer still owes; null when the question has no answer yet (draft). */
        public ?Money $owed,
        /** Credited after payment — a fact, not a pending refund. Null when nothing was. */
        public ?Money $creditedAfterPayment,
        /** The net given up on. Null unless the document was written off. */
        public ?Money $writtenOff,
        /** Output tax still on a written-off receivable. Null when none waits. */
        public ?Money $taxAwaitingReversal,
    ) {}

    public static function of(DocumentRef $document, Money $creditedAfterPayment): self
    {
        $zero = Money::of(0, $document->total->currency);
        $refund = $creditedAfterPayment->isZero() ? null : $creditedAfterPayment;

        return match ($document->status) {
            DocumentStatus::Draft => new self(null, null, null, null),
            DocumentStatus::Open => new self($document->outstanding(), $refund, null, null),
            DocumentStatus::Paid, DocumentStatus::Void, DocumentStatus::Credited => new self($zero, $refund, null, null),
            DocumentStatus::Uncollectible => new self(
                owed: null,
                creditedAfterPayment: $refund,
                writtenOff: $document->outstanding()->minus($document->outstandingTax()),
                taxAwaitingReversal: $document->vatReversedAt !== null || $document->outstandingTax()->isZero()
                    ? null
                    : $document->outstandingTax(),
            ),
        };
    }
}
