<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use Closure;

/**
 * An invoicer that does what the test tells it to, issuing and fetching alike.
 *
 * A class rather than another anonymous one inside a test file: the archiving
 * tests need to script the PDF fetch separately from the issue, and the two
 * existing copies of this double both answer `fetchPdf` with a fixed string.
 */
final class ScriptedInvoicer implements Invoicer
{
    public int $pdfFetches = 0;

    /**
     * @param  Closure(object): FiscalDocumentResult  $onIssue
     * @param  Closure(string): PdfResult  $onFetchPdf
     */
    public function __construct(
        private readonly Closure $onIssue,
        private readonly Closure $onFetchPdf,
    ) {}

    public function capabilities(): InvoicerCapabilities
    {
        return new InvoicerCapabilities(['storno', 'correction']);
    }

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
    {
        return ($this->onIssue)($request);
    }

    public function storno(StornoRequest $request): FiscalDocumentResult
    {
        return ($this->onIssue)($request);
    }

    public function correct(CorrectionRequest $request): FiscalDocumentResult
    {
        return ($this->onIssue)($request);
    }

    public function proforma(ProformaRequest $request): FiscalDocumentResult
    {
        return ($this->onIssue)($request);
    }

    public function receipt(ReceiptRequest $request): FiscalDocumentResult
    {
        return ($this->onIssue)($request);
    }

    public function fetchPdf(string $externalId): PdfResult
    {
        $this->pdfFetches++;

        return ($this->onFetchPdf)($externalId);
    }
}
