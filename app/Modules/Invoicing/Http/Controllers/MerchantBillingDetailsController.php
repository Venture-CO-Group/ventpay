<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Application\IssueMerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\MerchantBillingDetails;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantBuyer;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalFailure;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * `PUT /v1/merchants/{merchant}/customers/{customer}/billing` (Connect V7b,
 * HUMAN-QUEUE #152 (e)): the guest's invoice details, handed over by the
 * consumer app — name and full address are what the invoicer requires of a
 * private buyer. Personal data: kept for the invoice, never echoed, never in
 * the audit, the request log (`LogApiRequest`) or an event.
 */
final class MerchantBillingDetailsController
{
    public function __construct(
        private readonly MerchantBillingDetails $details,
        private readonly MerchantFiscalIssuance $issuance,
        private readonly Merchants $merchants,
        private readonly Customers $customers,
        private readonly TenantContext $tenants,
    ) {}

    public function update(Request $request, string $merchant, string $customer): JsonResponse
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:200'],
            'address' => ['required', 'array'],
            'address.country' => ['required', 'string', 'size:2', 'alpha'],
            'address.postal_code' => ['required', 'string', 'min:1', 'max:20'],
            'address.city' => ['required', 'string', 'min:1', 'max:100'],
            'address.line1' => ['required', 'string', 'min:1', 'max:200'],
            // Shapes, not registry lookups: the number of a Hungarian taxpayer is 8-1-2 digits; a
            // Community VAT number is a country prefix and 2-12 alphanumerics.
            'tax_number' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-Za-z][0-9A-Za-z\-\/. ]{3,31}\z/'],
            'eu_vat_number' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}[0-9A-Za-z]{2,12}\z/'],
            'email' => ['sometimes', 'nullable', 'email', 'max:254'],
        ]);

        if (! Str::isUuid($merchant) || ! Str::isUuid($customer)
            || $this->merchants->find($merchant) === null || ! $this->customers->visibleToCaller($customer)) {
            return Problem::response(404, 'not-found', 'Not found.', 'No such merchant or customer is visible to this caller.');
        }

        $this->details->remember($merchant, $customer, new MerchantBuyer(
            name: trim($v['name']),
            country: strtoupper($v['address']['country']),
            postalCode: trim($v['address']['postal_code']),
            city: trim($v['address']['city']),
            street: trim($v['address']['line1']),
            taxNumber: self::text($v['tax_number'] ?? null),
            euVatNumber: self::text($v['eu_vat_number'] ?? null),
            email: self::text($v['email'] ?? null),
        ));

        // The guest's invoices that were waiting for exactly this go out now.
        IssueMerchantFiscalDocuments::forDocuments($this->tenants, $this->issuance->requeue($merchant, [MerchantFiscalFailure::BuyerDataMissing->value], $customer));

        // Nothing of the details in the answer.
        return response()->json(['data' => ['merchant_id' => $merchant, 'customer_id' => $customer, 'stored' => true]]);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
