<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Platform\Domain\Contracts\TenantContext;

/**
 * The invoicer of the world bound at the moment of the CALL, not at the
 * moment of construction (ADR 0004 §9).
 *
 * A job is built — and its invoicer injected — before `runFor()` binds the
 * tenant and the mode, so the choice cannot be made in the container. Each
 * call asks the context, and the factory answers per world: test → the
 * Számlázz.hu test account or the NullInvoicer, live → the configured driver
 * behind INVOICING_LIVE. Nothing bound is refused (review): a document's
 * world is never guessed, least of all as live.
 */
final class ModeRoutingInvoicer implements Invoicer
{
    /** @var array<string, Invoicer> */
    private array $built = [];

    public function __construct(
        private readonly InvoicerFactory $factory,
        private readonly TenantContext $tenants,
    ) {}

    public function capabilities(): InvoicerCapabilities
    {
        return $this->current()->capabilities();
    }

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
    {
        return $this->current()->issue($request);
    }

    public function storno(StornoRequest $request): FiscalDocumentResult
    {
        return $this->current()->storno($request);
    }

    public function correct(CorrectionRequest $request): FiscalDocumentResult
    {
        return $this->current()->correct($request);
    }

    public function proforma(ProformaRequest $request): FiscalDocumentResult
    {
        return $this->current()->proforma($request);
    }

    public function receipt(ReceiptRequest $request): FiscalDocumentResult
    {
        return $this->current()->receipt($request);
    }

    public function findByReference(string $documentReference): ?FiscalDocumentResult
    {
        return $this->current()->findByReference($documentReference);
    }

    public function findByExternalKey(string $externalKey): ?FiscalDocumentResult
    {
        return $this->current()->findByExternalKey($externalKey);
    }

    public function fetchPdf(string $externalId): PdfResult
    {
        return $this->current()->fetchPdf($externalId);
    }

    private function current(): Invoicer
    {
        $mode = $this->tenants->mode();

        return $this->built[$mode->value] ??= $this->factory->forMode($mode);
    }
}
