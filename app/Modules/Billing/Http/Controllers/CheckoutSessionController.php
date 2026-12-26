<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Billing\Application\SubscriptionCheckouts;
use App\Modules\Billing\Domain\Checkout\SubscriptionCheckout;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\Pricing\SeatQuantity;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\Oidc\BillingProfile;
use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * `/v1/checkout-sessions` and `/v1/billing-portal-sessions` (HUMAN-QUEUE #119,
 * specifikáció 3.4 point 2): "send the customer here to pay".
 *
 * The consumer app names its customer by its own reference, picks a plan
 * version from the catalogue, and gets back the provider's hosted page. Card
 * data never passes through either app (SAQ-A); nothing provider-shaped comes
 * back except the page's address.
 */
final class CheckoutSessionController
{
    public function __construct(
        private readonly SubscriptionCheckouts $checkouts,
        private readonly Checkouts $cards,
        private readonly Customers $customers,
        private readonly PriceResolver $prices,
        private readonly TenantReturnOrigins $returnOrigins,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'plan_version_id' => ['required', 'string', 'uuid'],
            'currency' => ['required', 'string', 'size:3'],
            'interval' => ['sometimes', 'string', 'in:day,week,month,year'],
            'interval_count' => ['sometimes', 'integer', 'min:1', 'max:12'],
            // The seats (v1.33.0): a ceiling from configuration, and the price's
            // own rule below (`SeatQuantity`).
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:'.max(1, (int) Config::get('ventpay.billing.max_seat_quantity', 10000))],
            'success_url' => ['required', 'string', 'url:https', 'max:2048'],
            'cancel_url' => ['required', 'string', 'url:https', 'max:2048'],
            // Asked for only when the reference is new: the customer is made here.
            'customer' => ['sometimes', 'array'],
            'customer.name' => ['sometimes', 'string', 'max:255'],
            'customer.email' => ['sometimes', 'nullable', 'email', 'max:255'],
            // The `venture:billing` claims the person consented to share,
            // passed through by the app that holds them (ventSSO claim names).
            'billing' => ['sometimes', 'array'],
            'billing.billing_address' => ['sometimes', 'array'],
            'billing.billing_address.street_address' => ['sometimes', 'string', 'max:255'],
            'billing.billing_address.locality' => ['sometimes', 'string', 'max:120'],
            'billing.billing_address.postal_code' => ['sometimes', 'string', 'max:32'],
            'billing.billing_address.country' => ['sometimes', 'string', 'size:2'],
            // A business buyer (owner decision, 2026-10-13, HUMAN-QUEUE #119
            // (b)): the invoice is made out to the company, under its tax
            // number. `venture:company` claim names.
            'billing.company_name' => ['sometimes', 'string', 'max:255'],
            'billing.tax_number' => ['sometimes', 'string', 'max:32'],
            'billing.eu_vat_number' => ['sometimes', 'string', 'max:20', 'regex:/^[A-Za-z]{2}[0-9A-Za-z+*.]{2,12}$/'],
        ]);

        // Where the browser is sent back to (ventHub, 2026-12-25). A tenant
        // that has an allow-list (`tenant_return_urls`) gets it enforced here,
        // before anything is written; a tenant without one keeps the old
        // behaviour — enforcing an empty list would stop every running
        // integration the day this ships.
        if ($this->returnOrigins->all() !== []) {
            foreach (['success_url', 'cancel_url'] as $field) {
                if (! $this->returnOrigins->allows($validated[$field])) {
                    throw ValidationException::withMessages([$field => 'The address\'s origin is not on the tenant\'s allowed return origins.']);
                }
            }
        }

        // A bare reference — ventHub sends the ventSSO organisation id — is the
        // caller's own: it gets the caller's prefix, never another's.
        $validated['customer_ref'] = $this->customers->qualifyExternalRef($validated['customer_ref']);

        $taxNumber = $validated['billing']['tax_number'] ?? null;
        $billingCountry = strtoupper((string) ($validated['billing']['billing_address']['country'] ?? ''));

        if (is_string($taxNumber) && $billingCountry === 'HU' && preg_match('/^\d{8}-\d-\d{2}$/', trim($taxNumber)) !== 1) {
            // A Hungarian adószám goes onto the invoice as it is; a malformed
            // one would be refused by the invoicer only after the card was
            // charged.
            throw ValidationException::withMessages([
                'billing.tax_number' => 'A Hungarian tax number has the form 12345678-1-12.',
            ]);
        }

        $currency = strtoupper($validated['currency']);
        $interval = $validated['interval'] ?? 'month';
        $intervalCount = (int) ($validated['interval_count'] ?? 1);

        try {
            // Asked first, and on its own: the catalogue's "no such price" is
            // the only refusal that becomes this answer, and nothing is
            // written before it — no customer, no address.
            //
            // Through the resolver: a currency the plan has no price in is a
            // 422 unless the tenant switched the MNB-derived fallback on
            // (HUMAN-QUEUE #178 (e)), in which case the subscription this
            // checkout creates derives and pins the same price.
            $price = $this->prices->resolve($validated['plan_version_id'], $currency, $interval, $intervalCount)->price;
        } catch (InvalidArgumentException) {
            return Problem::response(
                status: 422,
                type: 'plan-price-not-found',
                title: 'No price for that plan, currency and interval.',
                detail: 'The plan_version_id has no published price in that currency and interval.',
            );
        }

        $quantity = (int) ($validated['quantity'] ?? 1);

        // Still before anything is written: a price that carries no seats, or
        // too few, refuses the quantity as a 422 (`Unprocessable`).
        SeatQuantity::assertAllowed($price->definition, $quantity);

        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer === null) {
            // A company buys under its own name: that is the invoice's buyer.
            $name = $validated['billing']['company_name'] ?? $validated['customer']['name'] ?? null;

            if (! is_string($name) || trim($name) === '') {
                return Problem::response(
                    status: 422,
                    type: 'customer-name-required',
                    title: 'A new customer needs a name.',
                    detail: 'The customer_ref is unknown in this tenant; send customer.name (or billing.company_name) to create it.',
                );
            }

            $customer = $this->customers->create(trim($name), $validated['customer']['email'] ?? null, $validated['customer_ref']);
        }

        $started = $this->checkouts->start(
            customerId: $customer->id,
            planVersionId: $validated['plan_version_id'],
            currency: $currency,
            interval: $interval,
            intervalCount: $intervalCount,
            successUrl: $validated['success_url'],
            cancelUrl: $validated['cancel_url'],
            // The idempotency middleware requires the key on every POST.
            idempotencyKey: (string) $request->header('Idempotency-Key'),
            billing: BillingProfile::fromClaims((array) ($validated['billing'] ?? [])),
            invoiceEmail: $validated['customer']['email'] ?? null,
            quantity: $quantity,
        );

        return response()->json(['data' => self::shape($started)], 201);
    }

    public function portal(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'return_url' => ['required', 'string', 'url:https', 'max:2048'],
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

        $portal = $this->cards->portal($customer->id, $validated['return_url'], (string) $request->header('Idempotency-Key'));

        // `url` is the provider's page, as it always was; `hosted_url` is ventPay's
        // own link to it (v1.33.0, additive).
        return response()->json(['data' => ['url' => $portal->url, 'hosted_url' => $portal->hostedUrl]], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private static function shape(SubscriptionCheckout $started): array
    {
        return [
            'id' => $started->checkout->id,
            'status' => $started->checkout->status->value,
            'url' => $started->checkout->url,
            'expires_at' => $started->checkout->expiresAt?->toIso8601String(),
            'customer_id' => $started->checkout->customerId,
            'subscription_id' => $started->subscription->id,
            'subscription_state' => $started->subscription->state->value,
            'billing_missing' => $started->billingMissing,
            // Additive (v1.33.0).
            'quantity' => $started->quantity,
            // ventPay's own `/r/{token}` link to `url` (v1.33.0, additive).
            'hosted_url' => $started->checkout->hostedUrl,
        ];
    }
}
