<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use InvalidArgumentException;
use RuntimeException;

/**
 * An invoicer that issues nothing.
 *
 * The numbers it hands out start with NULL-INV- and every result says
 * `isFiscal: false`, so no part of the system can mistake one for a document
 * the tax authority has seen. ventPay does not generate fiscal serial numbers
 * (the sixth prohibition); this is a placeholder that announces itself.
 *
 * The PDF is a fixture on disk — a real, tiny PDF, so the archiving path can
 * be exercised end to end without a provider.
 */
final class NullInvoicer implements Invoicer
{
    private int $issued = 0;

    /** @var array<string, string> externalId => number */
    private array $documents = [];

    public function capabilities(): InvoicerCapabilities
    {
        // Everything except reporting to the tax authority, which is the one
        // thing a fake must never claim.
        return new InvoicerCapabilities(['storno', 'correction', 'proforma', 'receipt', 'pdf_download']);
    }

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Invoice);
    }

    public function storno(StornoRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Storno);
    }

    public function correct(CorrectionRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Correction);
    }

    public function proforma(ProformaRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Proforma);
    }

    public function receipt(ReceiptRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Receipt);
    }

    public function fetchPdf(string $externalId): PdfResult
    {
        if (! array_key_exists($externalId, $this->documents)) {
            // Not an empty PDF: a zero-byte archive entry looks like a
            // successful download until someone opens it, years later.
            throw new InvalidArgumentException("No null-invoicer document '{$externalId}'.");
        }

        return new PdfResult($this->pdf());
    }

    private function document(FiscalDocumentKind $kind): FiscalDocumentResult
    {
        $this->issued++;

        $number = sprintf('NULL-INV-%04d', $this->issued);
        $externalId = 'null_doc_'.$this->issued;

        $this->documents[$externalId] = $number;

        return new FiscalDocumentResult(
            externalId: $externalId,
            number: $number,
            kind: $kind,
            isFiscal: false,
            pdf: new PdfResult($this->pdf()),
            navStatus: 'not_reported',
        );
    }

    private function pdf(): string
    {
        $path = resource_path('fixtures/null-invoice.pdf');
        $bytes = @file_get_contents($path);

        if ($bytes === false) {
            throw new RuntimeException("The null invoicer's PDF fixture is missing: {$path}");
        }

        return $bytes;
    }
}
