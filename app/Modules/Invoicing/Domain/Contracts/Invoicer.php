<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;

/**
 * Specifikáció 13.1. Fiscal documents, issued by somebody else.
 *
 * ventPay never generates a fiscal serial number and never calls the tax
 * authority: both belong to the invoicing provider, and the sixth prohibition
 * says so. What comes back is stored, not produced.
 *
 * An external id is a name, not a permission. Nothing here checks that a
 * document belongs to the bound tenant — knowing the id of one is not the
 * right to read it, and the application service that calls fetchPdf() has to
 * have established that from its own records first. It matters from M3
 * onward, when the PDF that comes back carries a real customer's data.
 */
interface Invoicer
{
    public function capabilities(): InvoicerCapabilities;

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult;

    public function storno(StornoRequest $request): FiscalDocumentResult;

    public function correct(CorrectionRequest $request): FiscalDocumentResult;

    public function proforma(ProformaRequest $request): FiscalDocumentResult;

    public function receipt(ReceiptRequest $request): FiscalDocumentResult;

    /**
     * Has the provider already issued a document for this reference?
     *
     * The fourth prohibition, applied to invoicing: the absence of an answer
     * is not information. A connection that died after thirty seconds may have
     * died before the request arrived or after the invoice was issued, and
     * those two look identical from here. Asking again without asking THIS
     * first is betting a real, numbered, tax-reported document on which of the
     * two it was.
     *
     * @return FiscalDocumentResult|null null when the provider has no document
     *                                   for this reference — not when it could
     *                                   not be asked, which is an outage
     */
    public function findByReference(string $documentReference): ?FiscalDocumentResult;

    public function fetchPdf(string $externalId): PdfResult;
}
