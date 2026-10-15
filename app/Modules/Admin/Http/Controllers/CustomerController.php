<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\CardExpiry;
use App\Modules\Admin\Domain\AdminRole;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Documents\NextInvoiceLine;
use App\Modules\Billing\Domain\Documents\NextInvoicePreview;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\PaymentDetails;
use App\Modules\Payments\Domain\Contracts\PaymentMethodDirectory;
use App\Modules\Payments\Domain\Payment\PaymentMethodSummary;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One customer's profile (specifikáció 20.1, 3): who, where, which tax
 * identity, which cards.
 *
 * 404 FOR EVERYTHING THAT IS NOT THIS TENANT'S CUSTOMER — another tenant's,
 * one that never existed, and an id that is not an id at all. Specifikáció
 * 21.3: the fact that something exists is itself information, so a foreign
 * id must not answer 403. Row level security is what makes the foreign one
 * invisible; this controller only has to not tell them apart.
 *
 * WHAT IS MONEY IS FOR `finance` (UI v2 U6): this route is `support` and above
 * because the page is about a person, but the next invoice and the payments
 * carry amounts, and `support` does not read those anywhere else. They are
 * null for a lower role, and the screen says why — not an empty list that
 * reads as "nothing owed".
 *
 * THE NEXT INVOICE IS THE BILLING RUN'S OWN: `BillingRun::previewNext()` runs
 * the run's line builders and tax step and writes nothing. There is no second
 * calculator on this page.
 */
final class CustomerController
{
    public function __invoke(
        Request $request,
        string $customer,
        AdminScope $scope,
        CustomerBrowse $browse,
        PaymentMethodDirectory $methods,
        Subscriptions $subscriptions,
        Catalogue $catalogue,
        BillingRun $billing,
        PaymentDetails $paymentDetails,
    ): Response {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);
        $seesMoney = $identity instanceof SsoIdentity && AdminRole::named('finance')->satisfiedBy($identity);
        $locale = MoneyDisplay::requestLocale();

        [$profile, $cards, $held, $payments] = $scope->forTenant($tenantId, function () use ($customer, $browse, $methods, $subscriptions, $catalogue, $billing, $paymentDetails, $seesMoney, $locale): array {
            $profile = $browse->profile($customer);

            if ($profile === null) {
                return [null, [], [], []];
            }

            $held = array_map(fn (SubscriptionRef $ref): array => [
                'id' => $ref->id,
                'state' => $ref->state->value,
                'plan' => $catalogue->plan($catalogue->version($ref->planVersionId)->planId)->name,
                'currency' => $ref->currency,
                'periodStart' => $ref->currentPeriodStart->toDateString(),
                'periodEnd' => $ref->currentPeriodEnd->toDateString(),
                'cancelAtPeriodEnd' => $ref->cancelAtPeriodEnd,
            ] + ($seesMoney ? ['nextInvoice' => $this->nextInvoice($billing->previewNext($ref->id), $locale)] : []), $subscriptions->forCustomer($customer));

            return [
                $profile,
                $methods->of($customer),
                $held,
                $seesMoney ? $paymentDetails->forCustomer($customer) : null,
            ];
        });

        abort_if($profile === null, 404);

        return Inertia::render('Customer', [
            'tenant' => $tenantId,
            'customer' => [
                'id' => $profile->id,
                'name' => $profile->name,
                'email' => $profile->email,
                'externalRef' => $profile->externalRef,
                'createdAt' => $profile->createdAt->toDateString(),
                'currency' => $profile->currency,
                'invoiceEmail' => $profile->invoiceEmail,
                'address' => $profile->address === null ? null : [
                    'country' => $profile->address->country,
                    'postalCode' => $profile->address->postalCode,
                    'city' => $profile->address->city,
                    'line1' => $profile->address->line1,
                    'line2' => $profile->address->line2,
                ],
                'taxIdentity' => $profile->taxIdentity === null ? null : [
                    'kind' => $profile->taxIdentity->kind,
                    'value' => $profile->taxIdentity->value,
                    'country' => $profile->taxIdentity->country,
                    // Null is "never checked", and the screen says so in
                    // words — not an empty cell that reads as "fine".
                    'validatedAt' => $profile->taxIdentity->validatedAt?->toDateString(),
                ],
            ],
            'paymentMethods' => array_map(fn (PaymentMethodSummary $card): array => [
                'brand' => $card->brand,
                'lastFour' => $card->lastFour,
                // The expiry the provider reported (D1); null when it never did.
                'expiry' => CardExpiry::label($card->expMonth, $card->expYear),
                'detachedAt' => $card->detachedAt?->toDateString(),
            ], $cards),
            'seesMoney' => $seesMoney,
            'subscriptions' => $held,
            // Newest first, the date as an instant: the screen groups by the
            // viewer's day. Amounts come formatted — the page never adds.
            'payments' => $payments === null ? null : array_map(fn (PaymentRef $p): array => [
                'id' => $p->id,
                'date' => ($p->createdAt ?? $p->settledAt)?->toIso8601String(),
                'state' => $p->state->value,
                'amount' => $p->amount->displayIn($locale),
            ], $payments),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nextInvoice(?NextInvoicePreview $preview, string $locale): ?array
    {
        if ($preview === null) {
            return null;
        }

        return [
            'periodStart' => $preview->periodStart->toDateString(),
            'periodEnd' => $preview->periodEnd->toDateString(),
            'raisedAt' => $preview->raisedAt->toDateString(),
            'inAdvance' => $preview->inAdvance,
            'subtotal' => $preview->subtotal->displayIn($locale),
            'tax' => $preview->tax->displayIn($locale),
            'total' => $preview->total->displayIn($locale),
            // Why the tax is not decided, as a code the screen translates —
            // null when it is. A zero tax that is really "not yet decided"
            // must not read as "tax-free".
            'taxReviewReason' => $preview->taxReviewReason,
            'lines' => array_map(fn (NextInvoiceLine $line): array => [
                'kind' => $line->kind->value,
                'quantity' => $line->quantity,
                'amount' => $line->amount->displayIn($locale),
            ], $preview->lines),
        ];
    }
}
