<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/** A partial refund or a data fix — never a full reversal (spec 13.3). */
final readonly class CorrectionRequest
{
    public function __construct(
        /** The fiscal number of the invoice being corrected — the provider's, not ours. */
        public string $number,
        public string $reason,
        /**
         * How much comes OFF the original, positive, with its net, VAT and
         * gross all stated.
         *
         * Positive because that is what a person deciding to give money back
         * decides; the adapter negates it once, where the provider's
         * dictionary lives. A sign flipped twice, or not at all, is a second
         * invoice for the same supply.
         */
        public FiscalAmounts $amounts,
        /**
         * The buyer, because a correction is a document in its own right and
         * the provider requires the same four fields on it. Read from the
         * same frozen billing document the original was built from, so the
         * two agree by construction.
         */
        public FiscalParty $buyer,
        /** Y-m-d; the ORIGINAL supply's date, not today. */
        public string $fulfilmentDate,
        public string $dueDate,
        public string $paymentMethod,
        public string $language,
        /** Our billing document, so a query-back can find this by our name for it. */
        public string $documentReference,
        /**
         * Two corrections of the same invoice are two different documents, so
         * nothing else in this request distinguishes a retry from a second
         * correction. Only the key does.
         */
        public string $idempotencyKey,
        public ?string $taxReference = null,
    ) {}
}
