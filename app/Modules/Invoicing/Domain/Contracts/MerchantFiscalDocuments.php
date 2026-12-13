<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\InvoicePdfNotReady;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalDocumentView;

/**
 * The read side (`/v1`): a payment's documents, one document, its PDF. The
 * caller has already established that the payment is visible to it.
 */
interface MerchantFiscalDocuments
{
    /** @return list<MerchantFiscalDocumentView> oldest first */
    public function forPayment(string $merchantPaymentId): array;

    public function find(string $documentId): ?MerchantFiscalDocumentView;

    /** @throws InvoicePdfNotReady */
    public function pdf(string $documentId): PdfResult;
}
