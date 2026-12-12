<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Invoicing\Application\IssueMerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalFailure;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerSettings;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerStatus;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantVatStatus;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Merchant\Merchant;
use App\Modules\Payments\Domain\Merchant\MerchantClosed;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * `/v1/merchants/{id}/invoicer` (ADR 0012 8., Connect V7a): the merchant's own
 * invoicer account.
 *
 * The API key (the provider's agent key) is write-only: it is validated by shape, handed to the
 * contract, and never echoed — not in the answer, not in a validation error
 * (the rules below have no message that quotes the value), not in the request
 * log (`LogApiRequest` keeps no body for this path).
 */
final class MerchantInvoicerController
{
    /**
     * The languages a Számlázz.hu document can be in that this API offers
     * (the OpenAPI enum); the adapter's own list is longer.
     */
    private const LANGUAGES = ['hu', 'en', 'de'];

    public function __construct(
        private readonly Merchants $merchants,
        private readonly MerchantInvoicers $invoicers,
        private readonly MerchantFiscalIssuance $issuance,
        private readonly TenantContext $tenants,
    ) {}

    public function update(Request $request, string $merchant): JsonResponse
    {
        $validated = $request->validate([
            // Printable ASCII, no whitespace: every provider key has that shape,
            // and nothing else can smuggle markup into the provider's XML.
            'api_key' => ['sometimes', 'string', 'min:16', 'max:255', 'regex:/^[\x21-\x7E]+\z/'],
            'settings' => ['required', 'array'],
            'settings.language' => ['required', Rule::in(self::LANGUAGES)],
            'settings.send_email' => ['required', 'boolean'],
            'settings.invoice_prefix' => ['sometimes', 'nullable', 'string', 'max:32'],
            'settings.block_name' => ['sometimes', 'nullable', 'string', 'max:64'],
            'tax_profile' => ['required', 'array'],
            'tax_profile.vat_status' => ['required', Rule::enum(MerchantVatStatus::class)],
            // ADR 0012 8. (b): none for a subject-exempt merchant, one for a VAT-registered one.
            'tax_profile.default_vat_rate_code' => [
                'nullable', 'string', 'max:20',
                'prohibited_if:tax_profile.vat_status,subject_exempt',
                'required_if:tax_profile.vat_status,vat_registered',
            ],
        ]);

        $found = $this->open($merchant);

        if ($found === null) {
            return self::notFound();
        }

        $view = $this->invoicers->configure(
            $found->id,
            $found->country,
            new MerchantInvoicerSettings(
                language: $validated['settings']['language'],
                sendEmail: (bool) $validated['settings']['send_email'],
                invoicePrefix: self::text($validated['settings']['invoice_prefix'] ?? null),
                blockName: self::text($validated['settings']['block_name'] ?? null),
                vatStatus: MerchantVatStatus::from($validated['tax_profile']['vat_status']),
                defaultVatRateCode: self::text($validated['tax_profile']['default_vat_rate_code'] ?? null),
            ),
            isset($validated['api_key']) ? (string) $validated['api_key'] : null,
        );

        // V7b: what waited for a working account (or a corrected tax profile)
        // goes out now, off this request.
        $this->releaseWaitingDocuments($found->id);

        return response()->json(['data' => $view->toArray()]);
    }

    public function destroy(string $merchant): JsonResponse|Response
    {
        // A closed merchant's key can still be deleted: that is the point.
        if ($this->merchants->find($merchant) === null) {
            return self::notFound();
        }

        $this->invoicers->remove($merchant);

        return response()->noContent();
    }

    public function test(string $merchant): JsonResponse
    {
        $found = $this->open($merchant);

        if ($found === null) {
            return self::notFound();
        }

        $result = $this->invoicers->test($found->id);

        if ($result->status === MerchantInvoicerStatus::Verified) {
            $this->releaseWaitingDocuments($found->id);
        }

        return response()->json(['data' => $result->toArray()]);
    }

    /**
     * Documents that failed for a cause the merchant has just had the chance to
     * fix go back in the queue. Documents that were rejected by the provider
     * stay: nothing here changes what the provider said.
     */
    private function releaseWaitingDocuments(string $merchantId): void
    {
        if ($this->issuance->requeue($merchantId, MerchantFiscalFailure::clearedByAccountFix()) > 0) {
            IssueMerchantFiscalDocuments::forDocuments($this->tenants, $this->issuance->due());
        }
    }

    /**
     * The merchant, visible to this caller and not closed.
     *
     * @throws MerchantClosed
     */
    private function open(string $id): ?Merchant
    {
        $merchant = $this->merchants->find($id);

        if ($merchant !== null && $merchant->status->isFinal()) {
            throw MerchantClosed::of($merchant->status);
        }

        return $merchant;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function notFound(): JsonResponse
    {
        return Problem::response(404, 'merchant-not-found', 'No such merchant.', 'No merchant with that id is visible to this caller.');
    }
}
