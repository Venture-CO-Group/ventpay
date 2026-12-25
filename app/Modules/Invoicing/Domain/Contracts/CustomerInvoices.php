<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\InvoicePdfNotReady;
use App\Modules\Invoicing\Domain\Invoicing\CustomerInvoice;
use App\Modules\Invoicing\Domain\Invoicing\CustomerInvoicePage;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;

/**
 * A customer's issued fiscal documents, as a consumer app may show them
 * (Vemoa M3.4, 2026-10-23): the invoice, and any correction, storno, receipt
 * or proforma that followed — only once the invoicer has issued them. Pending
 * and failed attempts are not documents yet.
 *
 * The PDF is the one the invoice pipeline already archived from the invoicer
 * (spec 13.4). Nothing renders a document here: the invoicer's own PDF is the
 * document, and a second rendering would be a second, unofficial one.
 */
interface CustomerInvoices
{
    /**
     * Newest first, keyset-paged on (issued_at, id).
     *
     * @throws \InvalidArgumentException for a cursor this list did not hand out
     */
    public function page(string $customerId, ?string $cursor, int $limit): CustomerInvoicePage;

    /**
     * One issued document of this tenant, or null — whoever's it is; the
     * caller decides whether its customer may be shown.
     */
    public function find(string $fiscalDocumentId): ?CustomerInvoice;

    /**
     * The issued invoice (not a correction, storno, receipt or proforma) of
     * one billing document — the newest, if the invoicer ever issued two — or
     * null while there is none: the public document page (M7.7) shows the
     * state then, and no number that does not exist yet.
     */
    public function invoiceOf(string $billingDocumentId): ?CustomerInvoice;

    /**
     * @throws InvoicePdfNotReady when the document is issued but its file
     *                            has not been archived (yet)
     */
    public function pdf(string $fiscalDocumentId): PdfResult;
}
