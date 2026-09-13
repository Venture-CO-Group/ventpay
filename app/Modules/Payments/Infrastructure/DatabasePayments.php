<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\ForbiddenDisputeTransition;
use App\Modules\Payments\Domain\Payment\MandateRef;
use App\Modules\Payments\Domain\Payment\NoMandate;
use App\Modules\Payments\Domain\Payment\PaymentMethodRef;
use App\Modules\Payments\Domain\Payment\PaymentNotSettled;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\PaymentStateMachine;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Payments\Domain\Payment\RefundTooLarge;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The payment flow (specifikáció 12.2 and 12.3).
 *
 * Holds three things together that must not drift: what the customer owes,
 * what we asked the provider, and what the provider said. Each attempt is its
 * own row, because a card that fails twice and then works has to stay
 * readable — dunning decides from that history, and a chargeback is defended
 * with it.
 *
 * Nothing provider-shaped reaches here: the gateway hands back an internal
 * status and an internal failure code, and this class decides what they mean
 * for a document.
 */
final class DatabasePayments implements Payments
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly GatewayFactory $gateways,
        private readonly BillingDocuments $documents,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly CurrentActor $actors,
        private readonly PaymentStateMachine $machine,
    ) {}

    public function storePaymentMethod(
        string $customerId,
        string $gatewayToken,
        ?string $brand = null,
        ?string $lastFour = null,
        ?int $expiresMonth = null,
        ?int $expiresYear = null,
    ): PaymentMethodRef {
        // The same token stored twice is the same method. The caller is a
        // hosted element's callback, which retries.
        $existing = $this->table('payment_methods')
            ->where('gateway_token', $gatewayToken)
            ->first();

        if ($existing !== null) {
            return $this->methodFrom($existing);
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->table('payment_methods')->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'customer_id' => $customerId,
            'gateway_token' => $gatewayToken,
            'provider' => $this->providerName(),
            'brand' => $brand,
            'last_four' => $lastFour,
            'expires_month' => $expiresMonth,
            'expires_year' => $expiresYear,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'payment_method.stored',
            resourceType: 'payment_method',
            resourceId: $id,
            actor: $this->actors->actor(),
            // Brand and last four only. The audit log is read by support, and
            // what support needs is "which card", not the card.
            changes: ['customer_id' => $customerId, 'brand' => $brand, 'last_four' => $lastFour],
        );

        return $this->methodFrom($this->table('payment_methods')->where('id', $id)->first());
    }

    public function acceptMandate(
        string $paymentMethodId,
        string $textVersion,
        string $text,
        ?string $countryCode = null,
    ): MandateRef {
        $this->method($paymentMethodId);

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->table('mandates')->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'payment_method_id' => $paymentMethodId,
            'accepted_at' => $now,
            'text_version' => $textVersion,
            'text' => $text,
            // Upper-cased here so the constraint is about a country code
            // rather than about how the caller typed one.
            'accepted_country' => $countryCode === null ? null : strtoupper($countryCode),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'mandate.accepted',
            resourceType: 'mandate',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: [
                'payment_method_id' => $paymentMethodId,
                'text_version' => $textVersion,
                'accepted_country' => $countryCode,
            ],
        );

        return $this->mandateFrom($this->table('mandates')->where('id', $id)->first());
    }

    public function payDocument(string $billingDocumentId, string $paymentMethodId): PaymentRef
    {
        return $this->collect($billingDocumentId, $paymentMethodId, offSession: false);
    }

    public function chargeOffSession(string $billingDocumentId, string $paymentMethodId): PaymentRef
    {
        return $this->collect($billingDocumentId, $paymentMethodId, offSession: true);
    }

    public function refund(string $paymentId, Money $amount, string $reasonCode): RefundRef
    {
        $payment = $this->find($paymentId);

        if (! $payment->state->isSettled()) {
            throw PaymentNotSettled::of($paymentId, $payment->state);
        }

        if ($amount->currency->code !== $payment->amount->currency->code) {
            throw new InvalidArgumentException(
                "A refund in {$amount->currency->code} cannot be taken from a payment in "
                ."{$payment->amount->currency->code}."
            );
        }

        // Against the sum, not against the payment: three refunds that each
        // fit inside it add up to more than was ever taken, and the provider
        // sends all three.
        $alreadyRefunded = Money::of(
            (int) $this->table('refunds')
                ->where('payment_id', $paymentId)
                ->whereIn('state', [PaymentState::Succeeded->value, PaymentState::Processing->value])
                ->sum('amount_minor'),
            $payment->amount->currency,
        );

        if ($alreadyRefunded->amountMinor + $amount->amountMinor > $payment->amount->amountMinor) {
            throw RefundTooLarge::of($amount, $alreadyRefunded, $payment->amount);
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        // Derived from the refund's own id, so a repeated job sends the same
        // key and the provider does not give the money back twice.
        $result = $this->gateway()->refund(new RefundRequest(
            paymentReference: (string) $payment->gatewayReference,
            amount: $amount,
            idempotencyKey: 'refund:'.$id,
            reason: $reasonCode,
        ));

        $state = $this->stateFrom($result->status);

        $this->database->connection()->transaction(function () use (
            $id, $paymentId, $amount, $reasonCode, $result, $state, $now
        ): void {
            $this->table('refunds')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'payment_id' => $paymentId,
                'amount_minor' => $amount->amountMinor,
                'currency' => $amount->currency->code,
                'state' => $state->value,
                'reason_code' => $reasonCode,
                'failure_code' => $result->status === PaymentIntentStatus::Failed ? 'refund_failed' : null,
                'gateway_reference' => $result->reference === '' ? null : $result->reference,
                'refunded_at' => $state->isSettled() ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'payment.refunded',
                resourceType: 'payment',
                resourceId: $paymentId,
                actor: $this->actors->actor(),
                changes: [
                    'refund_id' => $id,
                    'amount_minor' => $amount->amountMinor,
                    'currency' => $amount->currency->code,
                    'reason_code' => $reasonCode,
                ],
            );

            $this->outbox->record(new OutboxEvent('payment.refunded', [
                'payment_id' => $paymentId,
                'refund_id' => $id,
                'amount_minor' => $amount->amountMinor,
                'currency' => $amount->currency->code,
                'reason_code' => $reasonCode,
            ]));
        });

        return $this->refundFrom($this->table('refunds')->where('id', $id)->first());
    }

    public function detachPaymentMethod(string $paymentMethodId, string $reason): void
    {
        $method = $this->method($paymentMethodId);

        if (! $method->isUsable()) {
            // Already gone. Detaching twice is what a retried job does, and a
            // second provider call would answer with an error about an object
            // that no longer exists.
            return;
        }

        $this->gateway()->detachPaymentMethod($method->gatewayToken);

        $now = Date::now();

        $this->table('payment_methods')->where('id', $paymentMethodId)->update([
            'detached_at' => $now,
            'detached_reason' => $reason,
            'updated_at' => $now,
        ]);

        // The mandate goes with the method: consent was given for charging a
        // particular card, and it does not survive the card.
        $this->table('mandates')
            ->where('payment_method_id', $paymentMethodId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $now, 'updated_at' => $now]);

        $this->audit->record(
            action: 'payment_method.detached',
            resourceType: 'payment_method',
            resourceId: $paymentMethodId,
            actor: $this->actors->actor(),
            changes: ['reason' => $reason],
        );
    }

    public function openDispute(
        string $paymentId,
        string $gatewayReference,
        DisputeState $state,
        Money $amount,
        ?string $reason = null,
        ?Carbon $respondBy = null,
    ): DisputeRef {
        $payment = $this->find($paymentId);

        $existing = $this->table('disputes')->where('gateway_reference', $gatewayReference)->first();

        if ($existing !== null) {
            // The same dispute reported twice — which is what webhooks do —
            // is one row. Keyed by the provider's reference and not by the
            // payment, because one payment can be disputed more than once.
            return $this->disputeFrom($existing);
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->table('disputes')->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'payment_id' => $paymentId,
            'gateway_reference' => $gatewayReference,
            'state' => $state->value,
            'reason' => $reason,
            'amount_minor' => $amount->amountMinor,
            'currency' => $amount->currency->code,
            'opened_at' => $now,
            'respond_by' => $respondBy,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'dispute.opened',
            resourceType: 'dispute',
            resourceId: $id,
            actor: AuditActor::system(),
            changes: [
                'payment_id' => $paymentId,
                'state' => $state->value,
                'amount_minor' => $amount->amountMinor,
                'currency' => $amount->currency->code,
                'reason' => $reason,
            ],
        );

        $this->outbox->record(new OutboxEvent('dispute.opened', [
            'dispute_id' => $id,
            'payment_id' => $paymentId,
            'customer_id' => $payment->customerId,
            'state' => $state->value,
            'amount_minor' => $amount->amountMinor,
            'currency' => $amount->currency->code,
            'respond_by' => $respondBy?->toIso8601String(),
        ]));

        return $this->disputeFrom($this->table('disputes')->where('id', $id)->first());
    }

    public function advanceDispute(string $disputeId, DisputeState $to): DisputeRef
    {
        $row = $this->table('disputes')->where('id', $disputeId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No dispute {$disputeId} in this tenant.");
        }

        $from = DisputeState::from((string) $row->state);

        if (! in_array($to, $from->next(), true)) {
            throw ForbiddenDisputeTransition::between($from, $to);
        }

        $now = Date::now();

        $moved = $this->table('disputes')
            ->where('id', $disputeId)
            // Conditional on the state we decided from: two webhooks for the
            // same dispute arrive out of order more often than in order.
            ->where('state', $from->value)
            ->update([
                'state' => $to->value,
                'resolved_at' => $to->isResolved() ? $now : null,
                'updated_at' => $now,
            ]);

        if ($moved === 0) {
            throw ForbiddenDisputeTransition::between($from, $to);
        }

        $payment = $this->find((string) $row->payment_id);

        $this->audit->record(
            action: 'dispute.'.$to->value,
            resourceType: 'dispute',
            resourceId: $disputeId,
            actor: AuditActor::system(),
            changes: ['from' => $from->value, 'to' => $to->value],
        );

        if ($to === DisputeState::Lost) {
            // Specifikáció 12.6. Three consequences, and none of them are this
            // module's to carry out: the ledger reverses the revenue and books
            // the fee, and Entitlements decides what the customer keeps. The
            // default is immediate revocation, and the event says so rather
            // than assuming the consumer knows.
            $this->outbox->record(new OutboxEvent('dispute.lost', [
                'dispute_id' => $disputeId,
                'payment_id' => $payment->id,
                'customer_id' => $payment->customerId,
                'billing_document_id' => $payment->billingDocumentId,
                'amount_minor' => (int) $row->amount_minor,
                'currency' => (string) $row->currency,
                'entitlement_decision' => 'revoke',
            ]));
        }

        if ($to === DisputeState::Won) {
            $this->outbox->record(new OutboxEvent('dispute.won', [
                'dispute_id' => $disputeId,
                'payment_id' => $payment->id,
                'customer_id' => $payment->customerId,
                'amount_minor' => (int) $row->amount_minor,
                'currency' => (string) $row->currency,
            ]));
        }

        return $this->disputeFrom($this->table('disputes')->where('id', $disputeId)->first());
    }

    private function disputeFrom(object $row): DisputeRef
    {
        return new DisputeRef(
            id: (string) $row->id,
            paymentId: (string) $row->payment_id,
            gatewayReference: (string) $row->gateway_reference,
            state: DisputeState::from((string) $row->state),
            amount: Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
            openedAt: Carbon::parse((string) $row->opened_at),
            reason: $row->reason === null ? null : (string) $row->reason,
            respondBy: $row->respond_by === null ? null : Carbon::parse((string) $row->respond_by),
            resolvedAt: $row->resolved_at === null ? null : Carbon::parse((string) $row->resolved_at),
        );
    }

    public function find(string $paymentId): PaymentRef
    {
        $row = $this->table('payments')->where('id', $paymentId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No payment {$paymentId} in this tenant.");
        }

        return $this->paymentFrom($row);
    }

    private function collect(string $billingDocumentId, string $paymentMethodId, bool $offSession): PaymentRef
    {
        $method = $this->method($paymentMethodId);

        if (! $method->isUsable()) {
            throw new InvalidArgumentException(
                "Payment method {$paymentMethodId} was detached and cannot be charged."
            );
        }

        $mandate = null;

        if ($offSession) {
            // Before anything is written. Specifikáció 12.3: a
            // merchant-initiated charge without a mandate is a dispute we
            // cannot answer.
            $mandate = $this->liveMandate($paymentMethodId);

            if ($mandate === null) {
                throw NoMandate::forMethod($paymentMethodId);
            }
        }

        $existing = $this->table('payments')
            ->where('billing_document_id', $billingDocumentId)
            ->whereNotIn('state', [PaymentState::Failed->value, PaymentState::Canceled->value])
            ->first();

        if ($existing !== null) {
            // A live payment already covers this document. Returning it rather
            // than opening a second one is the whole of "started twice, charged
            // once" — and the partial unique index behind it is what survives
            // two workers racing.
            return $this->paymentFrom($existing);
        }

        $document = $this->documents->find($billingDocumentId);

        if ($document->status !== DocumentStatus::Open) {
            // Before any write. A draft has not been issued — its amounts can
            // still move, and collecting against a figure that is still
            // moving is how a customer is charged something the document
            // never said. A paid or voided one is not owed.
            throw new InvalidArgumentException(
                "Billing document {$billingDocumentId} is {$document->status->value}; only an open "
                .'document can be collected.'
            );
        }

        // The document's own frozen total, not a figure recomputed here: the
        // freeze exists so that what is collected is what was issued.
        $amount = $document->total;

        $paymentId = (string) Str::uuid();
        $now = Date::now();

        $this->table('payments')->insert([
            'id' => $paymentId,
            'tenant_id' => $this->tenants->id(),
            'billing_document_id' => $billingDocumentId,
            'customer_id' => $document->customerId,
            'payment_method_id' => $paymentMethodId,
            'mandate_id' => $mandate?->id,
            'state' => PaymentState::RequiresConfirmation->value,
            'amount_minor' => $amount->amountMinor,
            'currency' => $amount->currency->code,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->attempt($paymentId, $method, $mandate, $amount, $document->customerId, $offSession);
    }

    /**
     * One conversation with the provider about one payment.
     *
     * `$mandate` is required exactly when `$offSession` is true — the caller
     * has already refused the other combination — so the off-session branch
     * can read it without a null check that would suggest otherwise.
     */
    private function attempt(
        string $paymentId,
        PaymentMethodRef $method,
        ?MandateRef $mandate,
        Money $amount,
        string $customerReference,
        bool $offSession,
    ): PaymentRef {
        $ordinal = (int) $this->table('payment_attempts')->where('payment_id', $paymentId)->max('ordinal') + 1;
        // From the internal operation, never a random number (specifikáció
        // 12.4): a repeated job sends the same key, and the provider answers
        // with the first charge instead of making a second.
        $key = 'payment:'.$paymentId.':'.$ordinal;
        $attemptId = (string) Str::uuid();
        $now = Date::now();

        $this->table('payment_attempts')->insert([
            'id' => $attemptId,
            'tenant_id' => $this->tenants->id(),
            'payment_id' => $paymentId,
            'ordinal' => $ordinal,
            'idempotency_key' => $key,
            'off_session' => $offSession,
            'state' => PaymentState::Processing->value,
            'attempted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $result = $offSession && $mandate !== null
            ? $this->gateway()->confirmOffSession(new OffSessionRequest(
                amount: $amount,
                customerReference: $customerReference,
                paymentMethodToken: $method->gatewayToken,
                // The provider's own reference when it has one, ours
                // otherwise: a mandate we recorded before the provider knew
                // about it still has to be quoted on the charge.
                mandateReference: (string) ($mandate->gatewayReference ?? $mandate->id),
                idempotencyKey: $key,
            ))
            : $this->gateway()->createPaymentIntent(new PaymentIntentRequest(
                amount: $amount,
                customerReference: $customerReference,
                idempotencyKey: $key,
                paymentMethodToken: $method->gatewayToken,
            ));

        return $this->settle($paymentId, $attemptId, $result, $offSession);
    }

    private function settle(
        string $paymentId,
        string $attemptId,
        PaymentIntentResult $result,
        bool $offSession,
    ): PaymentRef {
        $state = $this->stateFrom($result->status);
        $now = Date::now();

        $this->database->connection()->transaction(function () use (
            $paymentId, $attemptId, $result, $state, $offSession, $now
        ): void {
            $from = PaymentState::from(
                (string) $this->table('payments')->where('id', $paymentId)->value('state')
            );

            if ($from !== $state) {
                $this->machine->assert($from, $state, 'gateway answered '.$result->status->value);
            }

            $this->table('payment_attempts')->where('id', $attemptId)->update([
                'state' => $state->value,
                'failure_code' => $result->failureCode,
                'gateway_reference' => $result->reference === '' ? null : $result->reference,
                'updated_at' => $now,
            ]);

            $this->table('payments')->where('id', $paymentId)->update([
                'state' => $state->value,
                'failure_code' => $result->failureCode,
                'gateway_reference' => $result->reference === '' ? null : $result->reference,
                'settled_at' => $state->isSettled() ? $now : null,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'payment.'.$state->value,
                resourceType: 'payment',
                resourceId: $paymentId,
                actor: $this->actors->actor(),
                changes: [
                    'attempt_id' => $attemptId,
                    'off_session' => $offSession,
                    'failure_code' => $result->failureCode,
                ],
            );
        });

        $payment = $this->find($paymentId);

        if ($state->isSettled()) {
            // Through the contract, not into Billing's table: the document is
            // Billing's row, and reaching into it from here is a boundary
            // crossing no import check would notice.
            $this->documents->markPaid($payment->billingDocumentId, (string) $payment->gatewayReference);

            $this->outbox->record(new OutboxEvent('payment.succeeded', [
                'payment_id' => $paymentId,
                'billing_document_id' => $payment->billingDocumentId,
                'customer_id' => $payment->customerId,
                'amount_minor' => $payment->amount->amountMinor,
                'currency' => $payment->amount->currency->code,
            ]));

            return $payment;
        }

        if ($state === PaymentState::RequiresAction) {
            // Specifikáció 12.3: never a silent retry. The event is what asks
            // the customer to come back and confirm, and without it an
            // off-session renewal simply stops with nobody told.
            $this->outbox->record(new OutboxEvent('payment.requires_action', [
                'payment_id' => $paymentId,
                'billing_document_id' => $payment->billingDocumentId,
                'customer_id' => $payment->customerId,
                'off_session' => $offSession,
                'action_url' => $result->requiresActionUrl,
            ]));

            return $payment;
        }

        if ($result->failureCode === null) {
            return $payment;
        }

        // The attempt did not go through, and the customer is not being asked
        // to do anything. That covers two different situations and dunning
        // needs to tell them apart, so the state travels with the event: a
        // `failed` payment is over, while `requires_payment_method` means the
        // intent is alive and another card would do.
        $failure = GatewayFailure::tryFrom($result->failureCode);

        $this->outbox->record(new OutboxEvent('payment.failed', [
            'payment_id' => $paymentId,
            'billing_document_id' => $payment->billingDocumentId,
            'customer_id' => $payment->customerId,
            'payment_state' => $state->value,
            'failure_code' => $result->failureCode,
            'retryable' => $failure?->isRetryable() ?? false,
            'needs_customer' => $failure?->needsCustomer() ?? false,
        ]));

        if ($failure?->mustDetach() ?? false) {
            // .claude/rules/payments.md: zero retries *and* the method off
            // file. Zero retries alone leaves the token there for the next
            // renewal to try, which is the same retry a month later.
            //
            // Not gated on the payment being terminal: a card refused as
            // stolen leaves the intent at `requires_payment_method`, which is
            // exactly the state where somebody would otherwise offer the same
            // card again.
            $this->detachPaymentMethod((string) $payment->paymentMethodId, $failure->value);
        }

        return $payment;
    }

    private function stateFrom(PaymentIntentStatus $status): PaymentState
    {
        return match ($status) {
            PaymentIntentStatus::RequiresPaymentMethod => PaymentState::RequiresPaymentMethod,
            PaymentIntentStatus::RequiresConfirmation => PaymentState::RequiresConfirmation,
            PaymentIntentStatus::RequiresAction => PaymentState::RequiresAction,
            PaymentIntentStatus::Processing => PaymentState::Processing,
            PaymentIntentStatus::Succeeded => PaymentState::Succeeded,
            PaymentIntentStatus::Failed => PaymentState::Failed,
            PaymentIntentStatus::Canceled => PaymentState::Canceled,
        };
    }

    private function liveMandate(string $paymentMethodId): ?MandateRef
    {
        $row = $this->table('mandates')
            ->where('payment_method_id', $paymentMethodId)
            ->whereNull('revoked_at')
            ->orderByDesc('accepted_at')
            ->first();

        return $row === null ? null : $this->mandateFrom($row);
    }

    private function method(string $paymentMethodId): PaymentMethodRef
    {
        $row = $this->table('payment_methods')->where('id', $paymentMethodId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No payment method {$paymentMethodId} in this tenant.");
        }

        return $this->methodFrom($row);
    }

    private function methodFrom(object $row): PaymentMethodRef
    {
        return new PaymentMethodRef(
            id: (string) $row->id,
            customerId: (string) $row->customer_id,
            gatewayToken: (string) $row->gateway_token,
            brand: $row->brand === null ? null : (string) $row->brand,
            lastFour: $row->last_four === null ? null : (string) $row->last_four,
            expiresMonth: $row->expires_month === null ? null : (int) $row->expires_month,
            expiresYear: $row->expires_year === null ? null : (int) $row->expires_year,
            detachedAt: $row->detached_at === null ? null : Carbon::parse((string) $row->detached_at),
        );
    }

    private function mandateFrom(object $row): MandateRef
    {
        return new MandateRef(
            id: (string) $row->id,
            paymentMethodId: (string) $row->payment_method_id,
            acceptedAt: Carbon::parse((string) $row->accepted_at),
            textVersion: (string) $row->text_version,
            acceptedCountry: $row->accepted_country === null ? null : (string) $row->accepted_country,
            gatewayReference: $row->gateway_reference === null ? null : (string) $row->gateway_reference,
            revokedAt: $row->revoked_at === null ? null : Carbon::parse((string) $row->revoked_at),
        );
    }

    private function paymentFrom(object $row): PaymentRef
    {
        return new PaymentRef(
            id: (string) $row->id,
            billingDocumentId: (string) $row->billing_document_id,
            customerId: (string) $row->customer_id,
            state: PaymentState::from((string) $row->state),
            amount: Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
            paymentMethodId: $row->payment_method_id === null ? null : (string) $row->payment_method_id,
            mandateId: $row->mandate_id === null ? null : (string) $row->mandate_id,
            gatewayReference: $row->gateway_reference === null ? null : (string) $row->gateway_reference,
            failureCode: $row->failure_code === null ? null : (string) $row->failure_code,
            settledAt: $row->settled_at === null ? null : Carbon::parse((string) $row->settled_at),
        );
    }

    private function refundFrom(object $row): RefundRef
    {
        return new RefundRef(
            id: (string) $row->id,
            paymentId: (string) $row->payment_id,
            amount: Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
            state: PaymentState::from((string) $row->state),
            reasonCode: (string) $row->reason_code,
            gatewayReference: $row->gateway_reference === null ? null : (string) $row->gateway_reference,
            failureCode: $row->failure_code === null ? null : (string) $row->failure_code,
            refundedAt: $row->refunded_at === null ? null : Carbon::parse((string) $row->refunded_at),
        );
    }

    private function gateway(): PaymentGateway
    {
        return $this->gateways->make();
    }

    private function providerName(): string
    {
        return (string) Config::get('ventpay.payments.driver', 'null');
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
