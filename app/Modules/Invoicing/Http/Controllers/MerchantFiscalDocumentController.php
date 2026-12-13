<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalDocumentView;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * `/v1/merchant-payments/{payment}/fiscal-documents` and
 * `/v1/merchant-fiscal-documents/{document}/pdf` (Connect V7b, ADR 0012 8.):
 * the invoices issued in a merchant's name for what its guests paid. Read-only.
 *
 * Who may see what is decided by the PAYMENT: `findVisible()` hides another
 * app's payments, a document is visible exactly when its payment is, and
 * anything else is the same 404 a foreign tenant's id gets. The answer carries
 * the invoicer's number and nothing of the provider; the buyer is not in it.
 */
final class MerchantFiscalDocumentController
{
    public function __construct(
        private readonly MerchantFiscalDocuments $documents,
        private readonly MerchantPayments $payments,
    ) {}

    public function index(string $payment): JsonResponse
    {
        if (! Str::isUuid($payment) || $this->payments->findVisible($payment) === null) {
            return self::notFound();
        }

        return response()->json(['data' => array_map(
            fn (MerchantFiscalDocumentView $document): array => $this->shape($document),
            $this->documents->forPayment($payment),
        )]);
    }

    public function pdf(string $document): JsonResponse|Response
    {
        $found = Str::isUuid($document) ? $this->documents->find($document) : null;

        if ($found === null || $this->payments->findVisible($found->merchantPaymentId) === null) {
            return self::notFound();
        }

        $pdf = $this->documents->pdf($found->id);

        // The number is the invoicer's string: reduced to what is safe in a header.
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $found->number) ?: 'invoice';

        return new Response($pdf->bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
            // A guest's name and address: never kept by a shared cache.
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(MerchantFiscalDocumentView $document): array
    {
        return [
            'id' => $document->id,
            'merchant_payment_id' => $document->merchantPaymentId,
            'kind' => $document->kind->value,
            'status' => $document->status->value,
            'number' => $document->number,
            'issued_at' => $document->issuedAt === null ? null : Carbon::instance($document->issuedAt)->toIso8601ZuluString(),
            // Minor units on the wire; `display` beside it, never parsed back.
            'total' => $document->total->toArrayLocalized(MoneyDisplay::requestLocale()),
            'error_code' => $document->errorCode?->value,
            'retryable' => $document->errorCode?->retryable(),
            'pdf_available' => $document->pdfAvailable,
        ];
    }

    private static function notFound(): JsonResponse
    {
        return Problem::response(404, 'not-found', 'Not found.', 'No such payment or document is visible to this caller.');
    }
}
