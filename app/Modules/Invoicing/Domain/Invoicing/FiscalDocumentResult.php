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
    ) {}
}
