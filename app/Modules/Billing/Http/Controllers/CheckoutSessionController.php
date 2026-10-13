<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Application\SubscriptionCheckouts;
use App\Modules\Billing\Domain\Checkout\SubscriptionCheckout;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\Oidc\BillingProfile;
use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Platform\Http\Problem\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        private readonly Catalogue $catalogue,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'plan_version_id' => ['required', 'string', 'uuid'],
            'currency' => ['required', 'string', 'size:3'],
            'interval' => ['sometimes', 'string', 'in:day,week,month,year'],
            'interval_count' => ['sometimes', 'integer', 'min:1', 'max:12'],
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
        ]);

        $currency = strtoupper($validated['currency']);
        $interval = $validated['interval'] ?? 'month';
        $intervalCount = (int) ($validated['interval_count'] ?? 1);

        try {
            // Asked first, and on its own: the catalogue's "no such price" is
            // the only refusal that becomes this answer, and nothing is
            // written before it — no customer, no address.
            $this->catalogue->priceFor($validated['plan_version_id'], $currency, $interval, $intervalCount);
        } catch (InvalidArgumentException) {
            return Problem::response(
                status: 422,
                type: 'plan-price-not-found',
                title: 'No price for that plan, currency and interval.',
                detail: 'The plan_version_id has no published price in that currency and interval.',
            );
        }

        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer === null) {
            $name = $validated['customer']['name'] ?? null;

            if (! is_string($name) || trim($name) === '') {
                return Problem::response(
                    status: 422,
                    type: 'customer-name-required',
                    title: 'A new customer needs a name.',
                    detail: 'The customer_ref is unknown in this tenant; send customer.name to create it.',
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

        $url = $this->cards->portal($customer->id, $validated['return_url'], (string) $request->header('Idempotency-Key'));

        return response()->json(['data' => ['url' => $url]], 201);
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
        ];
    }
}
