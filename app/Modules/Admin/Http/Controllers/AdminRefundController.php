<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AuthorizeSensitiveOperation;
use App\Modules\Admin\Application\SensitiveOperation;
use App\Modules\Admin\Application\SensitiveOperationRefused;
use App\Modules\Admin\Http\Controllers\Concerns\AnswersMoneyActions;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Requests\RefundPaymentRequest;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentNotSettled;
use App\Modules\Payments\Domain\Payment\RefundReferenceReused;
use App\Modules\Payments\Domain\Payment\RefundTooLarge;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * A person gives money back from the admin (ADR 0005, UI v2 U9).
 *
 * THE ORDER: the session's tenant (RLS: another tenant's payment is a 404
 * here, before anything else is asked) → the Domain's own ceiling, read first
 * so the person is told "too much" before "over your limit" → the limit and
 * the step-up (`AuthorizeSensitiveOperation`) → the Domain's `refund()`, which
 * enforces the ceiling again under a row lock. The audit line carries the
 * reference to the reason, never its words.
 *
 * `/v1` machine refunds do not come through here (D14).
 */
final class AdminRefundController
{
    use AnswersMoneyActions;

    public function __invoke(
        string $payment,
        RefundPaymentRequest $request,
        PaymentBrowse $browse,
        Payments $payments,
        AuthorizeSensitiveOperation $authorize,
        Reasons $reasons,
        AuditLog $audit,
    ): JsonResponse|RedirectResponse {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        $ref = $browse->detail($payment);

        abort_if($ref === null, 404);

        $back = "/admin/payments/{$ref->id}";
        $amount = Money::of($request->amountIn($ref->amount->currency), $ref->amount->currency);
        $flow = $browse->outflows([$ref])[$ref->id];
        $refundable = $ref->amount->minus($flow->refunded)->minus($flow->refundsInFlight)->minus($flow->withheld);

        // The ceiling: never more than refundable. Said before the limit, and
        // enforced again by the Domain under its own lock.
        if (! $ref->state->isSettled() || $amount->isGreaterThan($refundable)) {
            return $this->refusal($request, 'refund_too_large', 'The refund is more than what is still refundable on this payment.', 422, 'refund', $back);
        }

        $operation = new SensitiveOperation(
            identity: $identity,
            name: 'payment.refund',
            resourceType: 'payment',
            resourceId: $ref->id,
            amount: $amount,
            idempotencyKey: $request->idempotencyKey(),
            bodyHash: $request->bodyHash(),
        );

        try {
            $done = $authorize->run($operation, function () use ($reasons, $payments, $ref, $amount, $request): array {
                $reasonRef = $reasons->store('payment', $ref->id, 'payment.refund', $request->reason());
                $refund = $payments->refund($ref->id, $amount, $request->reasonCode(), $request->reference());

                return [$refund, $reasonRef];
            }, [
                // Raised before the gateway is asked, so no money has moved. A bare
                // InvalidArgumentException is not on this list: it can also come
                // from the gateway layer, after the call.
                RefundTooLarge::class, PaymentNotSettled::class, RefundReferenceReused::class,
            ]);
        } catch (SensitiveOperationRefused $e) {
            return $this->refused($request, $e, 'refund', $back);
        } catch (RefundTooLarge|PaymentNotSettled) {
            return $this->refusal($request, 'refund_too_large', 'The refund is more than what is still refundable on this payment.', 422, 'refund', $back);
        } catch (RefundReferenceReused|InvalidArgumentException) {
            return $this->refusal($request, 'refund_refused', 'The refund was refused.', 422, 'refund', $back);
        }

        [$refund, $reasonRef] = $done['result'];

        $audit->record(
            'admin.refund.performed',
            'payment',
            $ref->id,
            AuditActor::member($identity->subject),
            [
                'refund_id' => $refund->id,
                'amount_minor' => $amount->amountMinor,
                'currency' => $amount->currency->code,
                'reference_minor' => $done['referenceMinor'],
                'fx_rate_ids' => $done['fxRateIds'],
                'reason_code' => $request->reasonCode(),
                // The reference only (#72, #95 c, #108): the words live in `reasons`.
                'reason_ref' => $reasonRef,
            ],
        );

        return $this->done($request, $back, 'refunded', [
            'refunded' => true,
            'amount' => $refund->amount->displayIn(MoneyDisplay::requestLocale()),
            'state' => $refund->state->value,
        ]);
    }
}
