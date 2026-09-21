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

    public int $issueCalls = 0;

    public int $lookups = 0;

    public int $correctCalls = 0;

    public ?CorrectionRequest $lastCorrection = null;

    public int $stornoCalls = 0;

    public ?StornoRequest $lastStorno = null;

    public ?IssueInvoiceRequest $lastInvoice = null;

    /** @var list<string> Which reference the query-back was made with, in order. */
    public array $lookedUpFor = [];

    /** @var list<string> Which EXTERNAL KEY the query-back was made with, in order. */
    public array $lookedUpByKey = [];

    /**
     * Set by a test that wants the provider to HAVE the document.
     *
     * Public and settable rather than another constructor argument: the storno
     * branch is the only caller, and a fourth closure on every other test's
     * construction would be paid by all of them for one.
     *
     * @var (Closure(string): ?FiscalDocumentResult)|null
     */
    public ?Closure $onLookupByKey = null;

    /** @var list<string> Which identifier the PDF was asked for, in order. */
    public array $pdfRequestedFor = [];

    /**
     * @param  Closure(object): FiscalDocumentResult  $onIssue
     * @param  Closure(string): PdfResult  $onFetchPdf
     * @param  Closure(string): ?FiscalDocumentResult  $onLookup
     */
    public function __construct(
        private readonly Closure $onIssue,
        private readonly Closure $onFetchPdf,
        private readonly ?Closure $onLookup = null,
    ) {}

    public function findByReference(string $documentReference): ?FiscalDocumentResult
    {
        $this->lookups++;
        // WHICH reference, not just how many times. Without this a test could
        // not tell a query-back that searches on the right name from one that
        // searches on a name the provider never saw — and the second finds
        // nothing, for ever, which means a second real document after every
        // timeout.
        $this->lookedUpFor[] = $documentReference;

        return $this->onLookup === null ? null : ($this->onLookup)($documentReference);
    }

    public function findByExternalKey(string $externalKey): ?FiscalDocumentResult
    {
        // A SEPARATE tally. Counting both as `lookups` would make a test green
        // whichever name the code under test searched on — and which name it
        // searches on is the whole question for a storno.
        $this->lookedUpByKey[] = $externalKey;

        return $this->onLookupByKey === null ? null : ($this->onLookupByKey)($externalKey);
    }

    public function capabilities(): InvoicerCapabilities
    {
        return new InvoicerCapabilities(['storno', 'correction']);
    }

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
    {
        $this->lastInvoice = $request;

        $this->issueCalls++;

        return ($this->onIssue)($request);
    }

    public function storno(StornoRequest $request): FiscalDocumentResult
    {
        $this->stornoCalls++;
        $this->lastStorno = $request;

        return ($this->onIssue)($request);
    }

    public function correct(CorrectionRequest $request): FiscalDocumentResult
    {
        // Counted and kept separately from issuing, although both run the same
        // script: a correction test that asserted on `issueCalls` would be
        // green whichever method the code under test actually reached.
        $this->correctCalls++;
        $this->lastCorrection = $request;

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
        $this->pdfRequestedFor[] = $externalId;

        return ($this->onFetchPdf)($externalId);
    }
}
