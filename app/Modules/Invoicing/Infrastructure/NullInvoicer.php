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
 * The number is derived from the caller's idempotency key, not from a
 * counter. A counter lives in one instance, and the binding is scoped: two
 * billing runs would both start at NULL-INV-0001, collide on a unique index
 * or — worse, without one — put two unrelated invoices under one number and
 * overwrite each other's PDF in the archive. Derivation also means a repeated
 * job gets the same document back, which is what the key is for.
 *
 * The PDF is a fixture on disk — a real, tiny PDF, so the archiving path can
 * be exercised end to end without a provider.
 */
final class NullInvoicer implements Invoicer
{
    public function capabilities(): InvoicerCapabilities
    {
        // Everything except reporting to the tax authority, which is the one
        // thing a fake must never claim.
        return new InvoicerCapabilities(['storno', 'correction', 'proforma', 'receipt', 'pdf_download']);
    }

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Invoice, $request->idempotencyKey);
    }

    public function storno(StornoRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Storno, $request->idempotencyKey);
    }

    public function correct(CorrectionRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Correction, $request->idempotencyKey);
    }

    public function proforma(ProformaRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Proforma, $request->idempotencyKey);
    }

    public function receipt(ReceiptRequest $request): FiscalDocumentResult
    {
        return $this->document(FiscalDocumentKind::Receipt, $request->idempotencyKey);
    }

    public function fetchPdf(string $externalId): PdfResult
    {
        if (preg_match('/^null_doc_[0-9a-f]{16}$/', $externalId) !== 1) {
            // Not an empty PDF: a zero-byte archive entry reads as a
            // successful download until someone opens it, years later.
            throw new InvalidArgumentException("'{$externalId}' is not a null-invoicer document id.");
        }

        return new PdfResult($this->pdf());
    }

    private function document(FiscalDocumentKind $kind, string $idempotencyKey): FiscalDocumentResult
    {
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('A fiscal document needs an idempotency key.');
        }

        $digest = hash('sha256', $kind->value.':'.$idempotencyKey);

        return new FiscalDocumentResult(
            externalId: 'null_doc_'.substr($digest, 0, 16),
            // Eight digits keeps the NULL-INV-0001 shape while leaving room
            // for the derivation; a four-digit space would collide inside one
            // month of invoices.
            number: sprintf('NULL-INV-%08d', hexdec(substr($digest, 0, 7)) % 100_000_000),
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
