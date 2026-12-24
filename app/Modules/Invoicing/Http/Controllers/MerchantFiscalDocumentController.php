<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Invoicing\Application\IssueMerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\MerchantFiscal\FinalInvoiceRefusal;
use App\Modules\Invoicing\Domain\MerchantFiscal\FinalInvoiceRefused;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalDocumentView;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * `/v1/merchant-payments/{payment}/fiscal-documents` and
 * `/v1/merchant-fiscal-documents/{document}/pdf` (Connect V7b, ADR 0012 8.):
 * the invoices issued in a merchant's name for what its guests paid — and
 * `POST /v1/merchant-payments/{payment}/final-invoice` (v1.35.0): the final
 * invoice of a booking paid only as a deposit, "after the appointment".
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
        private readonly MerchantFiscalIssuance $issuance,
        private readonly TenantContext $tenants,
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

    /**
     * The final invoice "after the appointment": it deducts the deposit's
     * advance invoice and states the deposit as the full price. Opened here,
     * issued on the `invoicing` queue like every other merchant document — the
     * answer is the document as it stands (usually `pending`), and
     * `merchant_invoice.issued` / `.failed` follow.
     */
    public function finalInvoice(Request $request, string $payment): JsonResponse
    {
        if (! Str::isUuid($payment) || ($found = $this->payments->findVisible($payment)) === null) {
            return self::notFound();
        }

        $v = $request->validate([
            'service_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'remaining_amount' => ['sometimes', 'array:amount_minor,currency'],
            'remaining_amount.amount_minor' => ['required_with:remaining_amount', 'integer', 'min:0'],
            'remaining_amount.currency' => ['required_with:remaining_amount', 'string', 'size:3'],
        ]);

        if (isset($v['remaining_amount'])) {
            // Minor units are an integer on the wire; `0.0` is not one (1st prohibition).
            if (! is_int($request->input('remaining_amount.amount_minor'))) {
                throw ValidationException::withMessages(['remaining_amount.amount_minor' => 'The remaining amount is an integer in minor units.']);
            }

            if (strtoupper((string) $v['remaining_amount']['currency']) !== $found->amount->currency->code) {
                throw ValidationException::withMessages(['remaining_amount.currency' => 'The remaining amount is in the deposit\'s currency.']);
            }

            if ((int) $v['remaining_amount']['amount_minor'] !== 0) {
                return Problem::response(422, 'remaining-amount-not-supported', 'Remaining amount not supported.',
                    'This version settles a deposit as the full price: the remaining amount is 0. A balance collected outside ventPay is not invoiced by ventPay.');
            }
        }

        try {
            $id = $this->issuance->openFinalAfterAppointment($found->id, isset($v['service_date']) ? (string) $v['service_date'] : null);
        } catch (FinalInvoiceRefused $e) {
            return self::refused($e->refusal);
        }

        IssueMerchantFiscalDocuments::forDocuments($this->tenants, [$id]);

        $document = $this->documents->find($id) ?? throw new \RuntimeException('The final invoice just opened is not readable.');

        return response()->json(['data' => $this->shape($document)], 201);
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

    private static function refused(FinalInvoiceRefusal $refusal): JsonResponse
    {
        [$title, $detail] = match ($refusal) {
            FinalInvoiceRefusal::NotADeposit => ['Not a deposit.', 'Only a deposit has an advance invoice to deduct; this payment already has its invoice.'],
            FinalInvoiceRefusal::PaymentNotSucceeded => ['Deposit not settled.', 'The deposit has not succeeded, or part or all of it was refunded.'],
            FinalInvoiceRefusal::AdvanceInvoiceMissing => ['No advance invoice yet.', 'The deposit\'s advance invoice is not opened yet; ask again later.'],
            FinalInvoiceRefusal::AdvanceInvoiceFailed => ['Advance invoice failed.', 'The deposit\'s advance invoice was not issued; there is nothing to deduct.'],
            FinalInvoiceRefusal::FinalInvoiceExists => ['Final invoice exists.', 'The advance invoice has been deducted by a final invoice already.'],
            FinalInvoiceRefusal::BalancePaymentExists => ['Balance payment exists.', 'The booking has a balance payment; its invoice deducts the advance.'],
            FinalInvoiceRefusal::InvoicerNotConfigured => ['Merchant invoicer not configured.', 'The merchant has no invoicer account connected.'],
            FinalInvoiceRefusal::ServiceDateInFuture => ['Service date in the future.', 'The service date is after the merchant\'s today.'],
            FinalInvoiceRefusal::ServiceDateBeforeAdvance => ['Service date before the advance.', 'The service date is before the advance invoice\'s fulfilment date.'],
            FinalInvoiceRefusal::DepositRefundExists => ['Deposit has a refund.', 'The deposit has a pending or completed refund; the final invoice is not opened.'],
        };

        return Problem::response($refusal->status(), $refusal->value, $title, $detail);
    }

    private static function notFound(): JsonResponse
    {
        return Problem::response(404, 'not-found', 'Not found.', 'No such payment or document is visible to this caller.');
    }
}
