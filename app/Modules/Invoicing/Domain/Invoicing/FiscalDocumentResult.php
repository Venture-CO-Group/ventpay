<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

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
    ) {}
}
