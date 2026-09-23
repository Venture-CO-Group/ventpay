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
 *   paid           owed 0; refundDue = what was credited after payment
 *   void           owed 0 — there never was a debt
 *   uncollectible  owed 0; writtenOff = the net written off, and the tax
 *                  still on the receivable until the VAT reversal
 *                  (HUMAN-QUEUE #1/b: the NET is written off)
 *
 * `refundDue` comes from the credit rows' own split (`refund_due_minor`), not
 * from `credited`: a credit issued BEFORE payment reduced the claim and was
 * never a refund.
 */
final readonly class DocumentBalance
{
    private function __construct(
        /** What the customer still owes; null when the question has no answer yet (draft). */
        public ?Money $owed,
        /** Credited after payment: to be paid back. Null when nothing is. */
        public ?Money $refundDue,
        /** The net given up on. Null unless the document was written off. */
        public ?Money $writtenOff,
        /** Output tax still on a written-off receivable. Null when none waits. */
        public ?Money $taxAwaitingReversal,
    ) {}

    public static function of(DocumentRef $document, Money $refundDue): self
    {
        $zero = Money::of(0, $document->total->currency);
        $refund = $refundDue->isZero() ? null : $refundDue;

        return match ($document->status) {
            DocumentStatus::Draft => new self(null, null, null, null),
            DocumentStatus::Open => new self($document->outstanding(), $refund, null, null),
            DocumentStatus::Paid, DocumentStatus::Void => new self($zero, $refund, null, null),
            DocumentStatus::Uncollectible => new self(
                owed: $zero,
                refundDue: $refund,
                writtenOff: $document->outstanding()->minus($document->outstandingTax()),
                taxAwaitingReversal: $document->vatReversedAt !== null || $document->outstandingTax()->isZero()
                    ? null
                    : $document->outstandingTax(),
            ),
        };
    }
}
