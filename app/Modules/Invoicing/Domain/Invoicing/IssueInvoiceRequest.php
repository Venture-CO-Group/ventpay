<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

final readonly class IssueInvoiceRequest
{
    public function __construct(
        /** The internal billing document this fiscal document is issued for. */
        public string $documentReference,
        public FiscalParty $buyer,
        public FiscalAmounts $amounts,
        /** Y-m-d; the provider's own dictionary is the adapter's problem. */
        public string $fulfilmentDate,
        /**
         * Y-m-d, and REQUIRED by the provider's schema.
         *
         * A payment deadline is a statement to a customer, not a fact this
         * system holds — nothing in the billing document says when payment is
         * due, because collection is automatic. So it comes from
         * configuration with the issue date as its default, and the gate that
         * confirms the schema confirms this too (HUMAN-QUEUE #3): what a
         * ventPay invoice should say about its own due date is a commercial
         * decision, not an engineering one.
         */
        public string $dueDate,
        /** The provider prints this verbatim — "Bankkártya", "Átutalás". */
        public string $paymentMethod,
        /** Two letters: hu, en, de… The document is read by a customer. */
        public string $language,
        /**
         * Derived from the internal operation, never a random number. Issuing
         * is a state-changing call to somebody else's system, and specifikáció
         * 13.2 puts a retry loop in front of it: without a key, a repeated job
         * asks for a second real invoice.
         */
        public string $idempotencyKey,
        /*
         * NO EXCHANGE RATE, deliberately, and it is a gap rather than an
         * omission. The provider's schema has `arfolyam` and `arfolyamBank`,
         * and Hungarian law wants the forint VAT value on a foreign-currency
         * invoice — but the rate would arrive here as a float, which the
         * money rules forbid in this part of the system, and nothing yet
         * carries the `fx_rate_id` a document was converted at.
         *
         * Named in HUMAN-QUEUE #3 alongside the schema itself: a
         * foreign-currency fiscal document is not issuable until the Fx
         * module's rate travels with the billing document.
         */
        /** The legal basis a zero-rated document has to quote. */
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
        /**
         * What the document's one line is called; null is the configured
         * default. A token package names itself (HUMAN-QUEUE #84).
         */
        public ?string $lineDescription = null,
        /**
         * A note printed after the tax reference — for a token package,
         * that it is a single-purpose voucher (HUMAN-QUEUE #84).
         */
        public ?string $remark = null,
        /**
         * Connect V7b: an advance invoice or a final one. Standard is what
         * every platform invoice is, and what its body has always said.
         */
        public InvoiceRole $role = InvoiceRole::Standard,
        /** The advance invoice's number a final invoice deducts. */
        public ?string $advanceNumber = null,
        /** The merchant's own number-series prefix (not sent in the test world, which has its own). */
        public ?string $numberPrefix = null,
        /** The provider sends the document to the buyer's address (needs `FiscalParty::$email`). */
        public bool $sendEmail = false,
        /** Collected already — a card payment the invoice follows. */
        public bool $paid = false,
    ) {}
}
