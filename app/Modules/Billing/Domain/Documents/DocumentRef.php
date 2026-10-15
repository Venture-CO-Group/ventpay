<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

/**
 * A billing document as the rest of the system sees it.
 */
final readonly class DocumentRef
{
    public function __construct(
        public string $id,
        /** Null exactly when the document sells a token package (M6.4b). */
        public ?string $subscriptionId,
        public string $customerId,
        public DocumentStatus $status,
        public Carbon $periodStart,
        public Carbon $periodEnd,
        public Money $subtotal,
        public Money $discount,
        public Money $tax,
        public Money $total,
        /**
         * What credit notes have already taken off this document, gross and
         * tax. REQUIRED, and before the optional moments on purpose: a caller
         * that forgets them should not compile, because the caller that needed
         * them most — the collection path in Payments — cannot reach the
         * Billing tables at all, and quietly charged the original total after
         * a credit note had been issued.
         */
        public Money $credited,
        public Money $creditedTax,
        public ?Carbon $finalizedAt = null,
        public ?Carbon $voidedAt = null,
        /** When the claim was given up on. Null unless it was. */
        public ?Carbon $writtenOffAt = null,
        /**
         * When the output tax on a written-off claim was reversed — the
         * separate, human-approved act of HUMAN-QUEUE #1/b. Null until then,
         * and the tax stays on the receivable meanwhile.
         */
        public ?Carbon $vatReversedAt = null,
        public DocumentSource $source = DocumentSource::Subscription,
        /**
         * When the draft was raised — the day a period billed in advance is
         * supplied on (`SupplyDate`). Null only for a ref built by hand.
         */
        public ?Carbon $raisedAt = null,
    ) {}

    public function sellsTokens(): bool
    {
        return $this->source === DocumentSource::TokenPackage;
    }

    /**
     * What is still owed on this document: the total less what has been
     * credited.
     *
     * THE FIGURE TO COLLECT, and the figure to write off. The frozen total is
     * what the document SAID; this is what is left of it. Two different
     * questions, and answering the second with the first takes money from a
     * customer who has a credit note in their hand.
     */
    public function outstanding(): Money
    {
        return $this->total->minus($this->credited);
    }

    /**
     * The tax still standing on this document — what a VAT reversal may take
     * back, since a credit note has already taken its own share through its
     * own entry.
     */
    public function outstandingTax(): Money
    {
        return $this->tax->minus($this->creditedTax);
    }
}
