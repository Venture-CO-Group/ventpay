<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Payments\Domain\Contracts\PaymentMethodDirectory;
use App\Modules\Payments\Domain\Payment\PaymentMethodSummary;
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
 * THE HISTORY (billing documents, payments) is not here yet: it links to the
 * screens M5.1c-2 builds, and a history section that links nowhere is worse
 * than none.
 */
final class CustomerController
{
    public function __invoke(
        string $customer,
        AdminScope $scope,
        CustomerBrowse $browse,
        PaymentMethodDirectory $methods,
    ): Response {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        [$profile, $cards] = $scope->forTenant($tenantId, fn (): array => [
            $browse->profile($customer),
            $methods->of($customer),
        ]);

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
                'detachedAt' => $card->detachedAt?->toDateString(),
            ], $cards),
        ]);
    }
}
