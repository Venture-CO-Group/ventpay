<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AuthorizeSensitiveOperation;
use App\Modules\Admin\Application\CreditRefused;
use App\Modules\Admin\Application\SensitiveOperation;
use App\Modules\Admin\Application\SensitiveOperationRefused;
use App\Modules\Admin\Http\Controllers\Concerns\AnswersMoneyActions;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Requests\CreditDocumentRequest;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * A person issues a credit note from the admin (ADR 0005, UI v2 U9), through
 * the Billing Domain's `credit()` — gross, tax apportioned there from the
 * document's own frozen figures.
 *
 * The Domain gets a CODED reason: it is printed on the fiscal credit note and
 * written to the Domain's own audit, so the person's words never reach it —
 * they are filed in `reasons` and the admin audit line holds the reference.
 */
final class AdminCreditController
{
    use AnswersMoneyActions;

    public function __invoke(
        string $document,
        CreditDocumentRequest $request,
        BillingDocumentBrowse $browse,
        BillingDocuments $documents,
        AuthorizeSensitiveOperation $authorize,
        Reasons $reasons,
        AuditLog $audit,
    ): JsonResponse|RedirectResponse {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        $ref = $browse->detail($document);

        abort_if($ref === null, 404);

        $back = "/admin/documents/{$ref->id}";
        $amount = Money::of($request->amountIn($ref->total->currency), $ref->total->currency);

        if ($ref->sellsTokens() || ! in_array($ref->status, [DocumentStatus::Open, DocumentStatus::Paid], true)) {
            return $this->refusal($request, 'credit_not_allowed', 'Only an open or paid, non-token document can be credited.', 422, 'credit', $back);
        }

        if ($amount->isGreaterThan($ref->total->minus($ref->credited))) {
            return $this->refusal($request, 'credit_too_large', 'The credit is more than what is still uncredited on this document.', 422, 'credit', $back);
        }

        $operation = new SensitiveOperation(
            identity: $identity,
            name: 'billing_document.credit',
            resourceType: 'billing_document',
            resourceId: $ref->id,
            amount: $amount,
            idempotencyKey: $request->idempotencyKey(),
            bodyHash: $request->bodyHash(),
        );

        try {
            $done = $authorize->run($operation, function () use ($reasons, $documents, $ref, $amount, $request): string {
                $reasonRef = $reasons->store('billing_document', $ref->id, 'billing_document.credit', $request->reason());

                try {
                    $documents->credit($ref->id, $amount, $request->reasonCode(), $request->reference());
                } catch (InvalidArgumentException $e) {
                    throw CreditRefused::by($e);
                }

                return $reasonRef;
            }, [CreditRefused::class]);
        } catch (SensitiveOperationRefused $e) {
            return $this->refused($request, $e, 'credit', $back);
        } catch (CreditRefused|InvalidArgumentException) {
            return $this->refusal($request, 'credit_refused', 'The credit note was refused.', 422, 'credit', $back);
        }

        $audit->record(
            'admin.credit.performed',
            'billing_document',
            $ref->id,
            AuditActor::member($identity->subject),
            [
                'amount_minor' => $amount->amountMinor,
                'currency' => $amount->currency->code,
                'reference_minor' => $done['referenceMinor'],
                'fx_rate_ids' => $done['fxRateIds'],
                'reason_code' => $request->reasonCode(),
                'reason_ref' => $done['result'],
            ],
        );

        return $this->done($request, $back, 'credited', [
            'credited' => true,
            'amount' => $amount->displayIn(MoneyDisplay::requestLocale()),
        ]);
    }
}
