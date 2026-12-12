<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\MerchantRefundCeiling;
use App\Modules\Admin\Application\MoneyActionLimitView;
use App\Modules\Admin\Http\Controllers\Concerns\ShapesMerchantPayments;
use App\Modules\Admin\Http\Requests\RefundMerchantPaymentRequest;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundView;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Connect V6a: one merchant payment — amounts, platform fee, the card as
 * brand and last four (2nd prohibition, D1: from the read-back the mirror
 * stored, never a PAN), its refunds, and the refund dialog's affordance.
 *
 * NO PROVIDER REFERENCE (7th prohibition): the `MerchantPaymentView` the page
 * is built from carries none.
 */
final class MerchantPaymentController
{
    use ShapesMerchantPayments;

    public function __invoke(
        string $payment,
        Request $request,
        AdminScope $scope,
        MerchantPayments $payments,
        Merchants $merchants,
        MoneyActionLimitView $limitView,
        Tenants $tenants,
        TenantContext $context,
        Repository $config,
    ): Response {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $identity = $request->attributes->get('admin_identity');
        $locale = MoneyDisplay::requestLocale();

        $found = $scope->forTenant($tenantId, function () use ($payment, $payments, $merchants, $limitView, $tenants, $context, $config, $identity, $locale): ?array {
            $p = $payments->find($payment);

            if ($p === null) {
                return null;
            }

            $refunds = $payments->refundsOf($p->id);
            $refundable = MerchantRefundCeiling::of($p, $refunds);
            // The write's own first refusal (`AdminMerchantRefundController`):
            // no dialog for a refund that would be a 409.
            $connectOff = $context->mode()->isLive() && $config->get('ventpay.live.connect') !== true;

            return [
                'p' => $p,
                'merchant' => $merchants->find($p->merchantId),
                'refunds' => $refunds,
                // A hint: the write asks the ceiling and the limits again.
                'refund' => $identity instanceof SsoIdentity && $p->status->isRefundable() && $refundable->isPositive() && ! $tenants->isOffboarded() && ! $connectOff
                    ? [
                        'refundable' => $refundable->displayIn($locale),
                        'refundableMinor' => $refundable->amountMinor,
                        'currency' => $p->amount->currency->code,
                        'reasonCodes' => RefundMerchantPaymentRequest::codes(),
                        'limits' => $limitView->for($identity->roles, $identity->subject, $locale),
                    ]
                    : null,
            ];
        });

        abort_if($found === null, 404);

        $p = $found['p'];
        $card = $p->paymentMethod;

        return Inertia::render('MerchantPayment', [
            'tenant' => $tenantId,
            'payment' => [
                ...$this->paymentRow($p, $locale),
                'merchantName' => $found['merchant']?->displayName,
                'platformFee' => $p->platformFee->displayIn($locale),
                'platformFeeRefunded' => $p->platformFeeRefunded->displayIn($locale),
                'externalRef' => $p->externalRef,
                'succeededAt' => $p->succeededAt?->format('Y-m-d'),
                'card' => $card === null ? null : ['brand' => $card->brand->value, 'last4' => $card->last4],
            ],
            'refunds' => array_map(fn (MerchantRefundView $r): array => [
                'id' => $r->id,
                'amount' => $r->amount->displayIn($locale),
                'amountMinor' => $r->amount->amountMinor,
                'status' => $r->status->value,
                'origin' => $r->origin->value,
                'reason' => $r->reason?->value,
                'createdAt' => $r->createdAt->format('Y-m-d'),
            ], $found['refunds']),
            'refund' => $found['refund'],
            'refundDone' => session('refunded'),
        ]);
    }
}
