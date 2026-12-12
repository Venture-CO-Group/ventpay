<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Controllers\Concerns\ShapesMerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Connect V6a: one merchant — its state, what it still owes the provider (as
 * ventPay's requirement codes), and its payments. Read-only, `finance`.
 * Another tenant's merchant, or one in the other world, is a 404.
 */
final class MerchantController
{
    use ShapesMerchantPayments;

    private const PAYMENTS = 50;

    public function __invoke(string $merchant, AdminScope $scope, Merchants $merchants, MerchantPayments $payments): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $locale = MoneyDisplay::requestLocale();
        $codes = fn (array $list): array => array_map(fn (RequirementCode $c): string => $c->value, $list);

        $found = $scope->forTenant($tenantId, function () use ($merchant, $merchants, $payments): ?array {
            $m = $merchants->find($merchant);

            return $m === null ? null : [$m, $payments->page(merchantId: $m->id, limit: self::PAYMENTS)];
        });

        abort_if($found === null, 404);

        [$m, $page] = $found;

        return Inertia::render('Merchant', [
            'tenant' => $tenantId,
            'merchant' => [
                'id' => $m->id,
                'externalRef' => $m->externalRef,
                'displayName' => $m->displayName,
                'status' => $m->status->value,
                'chargesEnabled' => $m->chargesEnabled,
                'payoutsEnabled' => $m->payoutsEnabled,
                'requirements' => [
                    'currentlyDue' => $codes($m->currentlyDue),
                    'pastDue' => $codes($m->pastDue),
                    'eventuallyDue' => $codes($m->eventuallyDue),
                    'pendingVerification' => $codes($m->pendingVerification),
                ],
                'disabledReason' => $m->disabledReason?->value,
                'currentDeadline' => $m->currentDeadline?->toIso8601String(),
                'country' => $m->country,
                'currency' => $m->currency,
                'createdAt' => $m->createdAt->toDateString(),
            ],
            'payments' => array_map(fn ($p): array => $this->paymentRow($p, $locale), $page->payments),
            'morePayments' => $page->nextCursor !== null,
        ]);
    }
}
