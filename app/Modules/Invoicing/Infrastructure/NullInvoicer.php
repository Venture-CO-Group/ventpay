<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\InvoicePreviews;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Contracts\Issuers;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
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
    /** The fixture is the same bytes every time; reading it per document is waste. */
    private static ?string $fixture = null;

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly Issuers $issuers,
        private readonly InvoicePreviews $previews,
    ) {}

    public function capabilities(): InvoicerCapabilities
    {
        // Everything except reporting to the tax authority, which is the one
        // thing a fake must never claim.
        return new InvoicerCapabilities(['storno', 'correction', 'proforma', 'receipt', 'pdf_download']);
    }

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
    {
        $result = $this->document(FiscalDocumentKind::Invoice, $request->idempotencyKey);

        // Test mode's window on what the provider would have received: the
        // issuer, the VAT treatment, the amounts — never the buyer's name or
        // address. Same key, same number, one preview.
        $this->previews->record($result->externalId, $result->number, $result->kind->value, $request->documentReference, [
            'is_fiscal' => false,
            'issuer' => $this->issuers->current()->toArray(),
            'buyer' => [
                'country' => $request->buyer->country,
                'has_tax_number' => ($request->buyer->taxNumber !== null && $request->buyer->taxNumber !== '')
                    || ($request->buyer->euVatNumber !== null && $request->buyer->euVatNumber !== ''),
            ],
            'vat' => [
                'rate' => $request->amounts->rate,
                'treatment' => match (true) {
                    $request->outsideHungarianVat => 'outside_hungarian_vat',
                    ctype_digit($request->amounts->rate) => 'domestic',
                    default => 'zero_rated',
                },
                'tax_reference' => $request->taxReference,
            ],
            'amounts' => [
                'net' => self::money($request->amounts->net),
                'vat' => self::money($request->amounts->vat),
                'gross' => self::money($request->amounts->gross),
            ],
            'fulfilment_date' => $request->fulfilmentDate,
            'due_date' => $request->dueDate,
            'payment_method' => $request->paymentMethod,
            'language' => $request->language,
        ]);

        return $result;
    }

    /**
     * @return array{amount_minor: int, currency: string}
     */
    private static function money(Money $money): array
    {
        return ['amount_minor' => $money->amountMinor, 'currency' => $money->currency->code];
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

    public function findByReference(string $documentReference): ?FiscalDocumentResult
    {
        // Nothing was ever issued, so there is nothing to find. Not a
        // convenience: this driver derives its numbers from the idempotency
        // key, so asking twice already returns the same document — and
        // answering "yes, here it is" would let a caller believe a fiscal
        // document exists somewhere, which is the one claim a fake must never
        // make.
        return null;
    }

    public function findByExternalKey(string $externalKey): ?FiscalDocumentResult
    {
        // The same answer, for the same reason: this driver issues nothing,
        // so there is nothing under any name it could honestly hand back.
        return null;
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

        // Tenant-scoped: an idempotency key is unique within a tenant, not
        // across them, so two tenants sending the same key must not end up
        // with the same document number.
        $digest = hash('sha256', $this->tenants->id().':'.$kind->value.':'.$idempotencyKey);

        return new FiscalDocumentResult(
            externalId: 'null_doc_'.substr($digest, 0, 16),
            // The full 16 hex characters, not eight decimal digits: folding a
            // 28-bit prefix into 10^8 collides after about 24 000 documents,
            // and a repeated invoice number is the failure this derivation
            // exists to avoid.
            number: 'NULL-INV-'.substr($digest, 0, 16),
            kind: $kind,
            isFiscal: false,
            pdf: new PdfResult($this->pdf()),
            navStatus: 'not_reported',
        );
    }

    private function pdf(): string
    {
        if (self::$fixture !== null) {
            return self::$fixture;
        }

        $path = resource_path('fixtures/null-invoice.pdf');
        // is_readable first: no error suppression operator, no PHP warning in a test run.
        $bytes = is_readable($path) ? file_get_contents($path) : false;

        if ($bytes === false) {
            throw new RuntimeException("The null invoicer's PDF fixture is missing: {$path}");
        }

        return self::$fixture = $bytes;
    }
}
