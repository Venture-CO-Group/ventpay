<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/** A partial refund or a data fix — never a full reversal (spec 13.3); or, for a merchant, a balance added to a settling final invoice (`$increases`). */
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
        /**
         * Whether this document carries no Hungarian VAT at all.
         *
         * The provider has an element for it, and its purpose is that the
         * document is NOT reported to the Hungarian tax authority. Sending an
         * OSS or reverse-charge document without it files it as a domestic
         * VAT invoice bearing a rate that is not a domestic one.
         */
        public bool $outsideHungarianVat = false,
        /** The merchant's own number-series prefix (Connect V7b). */
        public ?string $numberPrefix = null,
        /**
         * The one correction that ADDS to the document it corrects (v1.38.1,
         * owner decision 2026-12-25): a balance paid after a final invoice
         * settled the deposit. The amounts stay positive either way; this flag
         * is the only thing that tells the adapter not to negate them.
         */
        public bool $increases = false,
        /** The correction's own day's quotation (M6.16, HUMAN-QUEUE #70 b); null for forint. */
        public ?FiscalExchangeRate $exchangeRate = null,
    ) {}
}
