<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AuthorizeSensitiveOperation;
use App\Modules\Admin\Application\MerchantRefundCeiling;
use App\Modules\Admin\Application\SensitiveOperation;
use App\Modules\Admin\Application\SensitiveOperationRefused;
use App\Modules\Admin\Http\Controllers\Concerns\AnswersMoneyActions;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Requests\RefundMerchantPaymentRequest;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotFound;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotRefundable;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundExceedsPayment;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundRefused;
use App\Modules\Payments\Domain\MerchantPayment\RequestKeyReused;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * A person gives a guest's money back from the admin, on the merchant's
 * account (Connect V6a, ADR 0012 2., 11.).
 *
 * THE SAME DOOR AS THE PLATFORM REFUND (`AdminRefundController`): the
 * session's tenant and world (another tenant's payment, or the other world's,
 * is a 404) → the ceiling, said before the limit → the role limit and, above
 * the 100 000 Ft reference amount, the step-up (`AuthorizeSensitiveOperation`;
 * a non-HUF amount is converted at the MNB rate, one rounding, fail-closed)
 * → the V4b Domain call, `MerchantRefunds::refund()`, which checks the
 * ceiling again under its row lock and sends the row's own key to the
 * provider.
 *
 * THE LIVE WORLD WITHOUT `CONNECT_LIVE` is a 409 before anything is asked —
 * no step-up is spent on a refund that cannot happen.
 *
 * The audit line carries the reason's reference, never its words.
 */
final class AdminMerchantRefundController
{
    use AnswersMoneyActions;

    public function __invoke(
        string $payment,
        RefundMerchantPaymentRequest $request,
        MerchantPayments $payments,
        MerchantRefunds $refunds,
        AuthorizeSensitiveOperation $authorize,
        Reasons $reasons,
        AuditLog $audit,
        TenantContext $tenants,
        Repository $config,
    ): JsonResponse|RedirectResponse {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        $back = "/admin/merchant-payments/{$payment}";

        if ($tenants->mode()->isLive() && $config->get('ventpay.live.connect') !== true) {
            return $this->refusal($request, 'connect_not_live', 'Merchant refunds in the live world need CONNECT_LIVE, which is off.', 409, 'refund', $back);
        }

        $found = $payments->find($payment);

        abort_if($found === null, 404);

        $amount = Money::of($request->amountIn($found->amount->currency), $found->amount->currency);
        $refundable = MerchantRefundCeiling::of($found, $payments->refundsOf($found->id));

        if (! $found->status->isRefundable() || $amount->isGreaterThan($refundable)) {
            return $this->refusal($request, 'refund_too_large', 'The refund is more than what is still refundable on this payment.', 422, 'refund', $back);
        }

        $reason = MerchantRefundReason::from($request->reasonCode());
        $operation = new SensitiveOperation(
            identity: $identity,
            name: 'merchant_payment.refund',
            resourceType: 'merchant_payment',
            resourceId: $found->id,
            amount: $amount,
            idempotencyKey: $request->idempotencyKey(),
            bodyHash: $request->bodyHash(),
        );

        try {
            $done = $authorize->run($operation, function () use ($reasons, $refunds, $found, $amount, $reason, $request, $identity): array {
                $reasonRef = $reasons->store('merchant_payment', $found->id, 'merchant_payment.refund', $request->reason());
                $refund = $refunds->refund($found->id, $amount, $reason, $request->requestKey($identity->subject));

                return [$refund, $reasonRef];
            }, [
                // Raised before the provider is asked: no money moved.
                MerchantRefundExceedsPayment::class, MerchantPaymentNotRefundable::class, MerchantPaymentNotFound::class,
                RequestKeyReused::class, ConnectNotLive::class,
            ]);
        } catch (SensitiveOperationRefused $e) {
            return $this->refused($request, $e, 'refund', $back);
        } catch (MerchantRefundExceedsPayment|MerchantPaymentNotRefundable) {
            return $this->refusal($request, 'refund_too_large', 'The refund is more than what is still refundable on this payment.', 422, 'refund', $back);
        } catch (ConnectNotLive) {
            return $this->refusal($request, 'connect_not_live', 'Merchant refunds in the live world need CONNECT_LIVE, which is off.', 409, 'refund', $back);
        } catch (RequestKeyReused|MerchantRefundRefused|MerchantPaymentNotFound) {
            return $this->refusal($request, 'refund_refused', 'The refund was refused.', 422, 'refund', $back);
        }

        [$refund, $reasonRef] = $done['result'];

        $audit->record(
            'admin.merchant_refund.performed',
            'merchant_payment',
            $found->id,
            AuditActor::member($identity->subject),
            [
                'refund_id' => $refund->id,
                'merchant_id' => $found->merchantId,
                'amount_minor' => $amount->amountMinor,
                'currency' => $amount->currency->code,
                'reference_minor' => $done['referenceMinor'],
                'fx_rate_ids' => $done['fxRateIds'],
                'reason_code' => $reason->value,
                // The reference only (#72, #95 c, #108): the words live in `reasons`.
                'reason_ref' => $reasonRef,
            ],
        );

        return $this->done($request, $back, 'refunded', [
            'refunded' => true,
            'amount' => $refund->amount->displayIn(MoneyDisplay::requestLocale()),
            'state' => $refund->status->value,
        ]);
    }
}
