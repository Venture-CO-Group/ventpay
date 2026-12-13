<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Controllers\Concerns\ShapesMerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantOffPlatformCharges;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Merchant\RequirementCode;
use App\Modules\Payments\Domain\MerchantPayment\OffPlatformChargeView;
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

    public function __invoke(string $merchant, AdminScope $scope, Merchants $merchants, MerchantPayments $payments, MerchantOffPlatformCharges $offPlatform): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $locale = MoneyDisplay::requestLocale();
        $codes = fn (array $list): array => array_map(fn (RequirementCode $c): string => $c->value, $list);

        $found = $scope->forTenant($tenantId, function () use ($merchant, $merchants, $payments, $offPlatform): ?array {
            $m = $merchants->find($merchant);

            return $m === null ? null : [$m, $payments->page(merchantId: $m->id, limit: self::PAYMENTS), $offPlatform->forMerchant($m->id, self::PAYMENTS), $offPlatform->countFor($m->id)];
        });

        abort_if($found === null, 404);

        [$m, $page, $observed, $observedCount] = $found;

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
            // V6b (#169 (b)): charges on a card ventPay cloned, made outside ventPay — an
            // observation, never money. ventPay ids' worth of detail: no provider reference.
            'offPlatformCharges' => array_map(fn (OffPlatformChargeView $c): array => [
                'id' => $c->id,
                'detectedAt' => $c->detectedAt->format(DATE_ATOM),
                'amount' => MoneyDisplay::format($c->amount, $locale),
                'state' => $c->state->value,
                'cardBrand' => $c->cardBrand->value,
                'cardLast4' => $c->cardLast4,
            ], $observed),
            'offPlatformCount' => $observedCount,
        ]);
    }
}
