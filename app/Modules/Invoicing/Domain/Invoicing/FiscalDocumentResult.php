<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use App\Modules\Platform\Domain\Money\Money;

/**
 * What the invoicer issued.
 *
 * `isFiscal` is part of the answer, not an afterthought: a number that looks
 * like an invoice number but was generated here rather than by an invoicing
 * provider must never be presented as one (the sixth prohibition).
 */
final readonly class FiscalDocumentResult
{
    public function __construct(
        public string $externalId,
        public string $number,
        public FiscalDocumentKind $kind,
        public bool $isFiscal,
        public ?PdfResult $pdf = null,
        /** What the provider reported about the tax authority, verbatim. */
        public string $navStatus = 'not_reported',
        /**
         * What the provider calls this document, verbatim, when it says.
         *
         * Only a lookup fills this in, and only because a lookup can answer
         * with a DIFFERENT document than the one asked about: an external
         * identifier or an order number can end up on both an invoice and the
         * cancellation of it, and the answer is the most recent holder. A
         * caller that asked "was my cancellation issued?" has to be able to
         * tell a yes from the invoice itself coming back.
         */
        public ?string $providerType = null,
        /**
         * The net and gross the invoicer says it printed, when the answer
         * carried a total at all (HUMAN-QUEUE #62 (c)).
         *
         * Named args and a default of null on both, so every existing
         * constructor call — and every driver that has nothing to report —
         * keeps working unchanged. `NullInvoicer` never sets these: it is not
         * a real invoicer, and a placeholder that answered "the total agrees"
         * would be reporting on a document that does not exist.
         *
         * Absence is not a failure: `ventpay:check-fiscal` reads a null total
         * as "nothing reported to compare", never as a mismatch.
         */
        public ?Money $reportedNet = null,
        public ?Money $reportedGross = null,
        /**
         * The answer carried a total this adapter could not read — a comma
         * decimal point, a thousands separator, an exponent, a sign it does
         * not expect, or digits past what the currency's minor unit can
         * hold — as against carrying none at all.
         *
         * A DIFFERENT fact from `reportedNet`/`reportedGross` being null, and
         * the two must not be conflated: absence is "nothing to compare",
         * this is "something disagreed and we cannot even say by how much" —
         * and the second one alarms.
         */
        public bool $reportedUnreadable = false,
    ) {}
}
