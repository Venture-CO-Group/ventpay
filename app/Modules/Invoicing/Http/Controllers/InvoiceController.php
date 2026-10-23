<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Http\Controllers;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\CustomerInvoices;
use App\Modules\Invoicing\Domain\Invoicing\CustomerInvoice;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Http\Problem\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * `/v1/invoices` (Vemoa M3.4, 2026-10-23): a consumer app's customer's
 * issued documents, and the PDF the invoicer produced for each.
 *
 * Who may see whose: the customer is found by the app's OWN reference
 * (`findByExternalRef()` hides another app's customers), and a PDF asked for
 * by id is checked the same way (`visibleToCaller()`), so a document id
 * learned elsewhere opens nothing. Anything not visible is a 404, the same
 * answer a foreign tenant's id gets.
 */
final class InvoiceController
{
    public function __construct(
        private readonly CustomerInvoices $invoices,
        private readonly Customers $customers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'cursor' => ['sometimes', 'string', 'max:256'],
        ]);

        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer === null) {
            return Problem::response(
                status: 404,
                type: 'customer-not-found',
                title: 'No customer carries that reference.',
                detail: 'The customer_ref is unknown in this tenant.',
            );
        }

        try {
            $page = $this->invoices->page($customer->id, $validated['cursor'] ?? null, (int) ($validated['limit'] ?? 50));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['cursor' => 'The cursor is not usable.']);
        }

        return response()->json([
            'data' => array_map(fn (CustomerInvoice $invoice): array => $this->shape($invoice, $customer->externalRef), $page->invoices),
            'meta' => ['next_cursor' => $page->nextCursor, 'limit' => $page->limit],
        ]);
    }

    public function pdf(string $invoice): Response
    {
        $found = $this->invoices->find($invoice);

        if ($found === null || ! $this->customers->visibleToCaller($found->customerId)) {
            abort(404);
        }

        $pdf = $this->invoices->pdf($found->id);

        // The invoicer's number, reduced to what is safe in a header: it is
        // the provider's string, and a quote or a newline in it must not
        // become a second header.
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $found->number) ?: 'invoice';

        return new Response($pdf->bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
            // A buyer's name and address: never kept by a shared cache.
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(CustomerInvoice $invoice, ?string $customerRef): array
    {
        return [
            'id' => $invoice->id,
            'billing_document_id' => $invoice->billingDocumentId,
            'customer_ref' => $customerRef,
            'kind' => $invoice->kind->value,
            'number' => $invoice->number,
            'is_fiscal' => $invoice->isFiscal,
            // Minor units on the wire; `display` beside it, never parsed back.
            'total' => $invoice->total?->toArrayLocalized(MoneyDisplay::requestLocale()),
            'issued_at' => $invoice->issuedAt->toIso8601ZuluString(),
            'pdf_available' => $invoice->pdfAvailable,
        ];
    }
}
