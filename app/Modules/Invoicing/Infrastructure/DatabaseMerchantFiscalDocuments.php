<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\InvoicePdfNotReady;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalDocumentView;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalFailure;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalKind;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalStatus;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The read side of the merchants' fiscal documents (`/v1`). One query per call,
 * whatever the number of documents: the figures live on the row.
 */
final readonly class DatabaseMerchantFiscalDocuments implements MerchantFiscalDocuments
{
    public function __construct(
        private DatabaseManager $database,
        private Currencies $currencies,
        private Container $container,
    ) {}

    public function forPayment(string $merchantPaymentId): array
    {
        if (! Str::isUuid($merchantPaymentId)) {
            return [];
        }

        return $this->table()->where('merchant_payment_id', $merchantPaymentId)
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (object $row): MerchantFiscalDocumentView => $this->view($row))->all();
    }

    public function find(string $documentId): ?MerchantFiscalDocumentView
    {
        if (! Str::isUuid($documentId)) {
            return null;
        }

        $row = $this->table()->where('id', $documentId)->first();

        return $row === null ? null : $this->view($row);
    }

    /**
     * What `ventpay:prune-merchant-fiscal` leaves in `pdf_reference` once the retention date
     * has passed and the file is gone (the platform prune's marker, `FiscalRetentionEligibility`).
     */
    private const RETENTION_MARKER = '[retention]';

    public function pdf(string $documentId): PdfResult
    {
        $reference = $this->table()->where('id', $documentId)->where('state', 'issued')->value('pdf_reference');

        if (! is_string($reference) || $reference === '' || $reference === self::RETENTION_MARKER) {
            // Not archived yet — or discarded at the end of its retention: no file to ask the archive for.
            throw InvoicePdfNotReady::create();
        }

        try {
            return $this->container->make(DocumentArchive::class)->retrieve($reference);
        } catch (\InvalidArgumentException|RuntimeException $e) {
            // Ours to look into, not the caller's: logged with the id, answered "not ready".
            Log::warning('An archived merchant invoice PDF could not be read back.', [
                'merchant_fiscal_document_id' => $documentId,
                'exception' => $e::class,
            ]);

            throw InvoicePdfNotReady::create();
        }
    }

    private function view(object $row): MerchantFiscalDocumentView
    {
        $status = MerchantFiscalStatus::fromState((string) $row->state);

        return new MerchantFiscalDocumentView(
            id: (string) $row->id,
            merchantPaymentId: (string) $row->merchant_payment_id,
            merchantId: (string) $row->merchant_id,
            kind: MerchantFiscalKind::from((string) $row->kind),
            status: $status,
            number: $row->number === null ? null : (string) $row->number,
            issuedAt: $row->issued_at === null ? null : new DateTimeImmutable((string) $row->issued_at),
            total: Money::of((int) $row->gross_minor, $this->currencies->get((string) $row->currency)),
            errorCode: $status === MerchantFiscalStatus::Failed && $row->last_error_code !== null
                ? MerchantFiscalFailure::from((string) $row->last_error_code)
                : null,
            pdfAvailable: is_string($row->pdf_reference) && $row->pdf_reference !== '' && $row->pdf_reference !== self::RETENTION_MARKER,
        );
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('merchant_fiscal_documents');
    }
}
