<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentNoLongerPayable;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\ActionLinks;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Gateway\FeeEvent;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\RefundResult;
use App\Modules\Payments\Domain\GatewayTakesNoNewCharges;
use App\Modules\Payments\Domain\Payment\ClosedDocumentMoney;
use App\Modules\Payments\Domain\Payment\ConcurrentPaymentChange;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\ForbiddenDisputeTransition;
use App\Modules\Payments\Domain\Payment\ForbiddenPaymentTransition;
use App\Modules\Payments\Domain\Payment\GatewayWouldNotCancel;
use App\Modules\Payments\Domain\Payment\MandateRef;
use App\Modules\Payments\Domain\Payment\NoMandate;
use App\Modules\Payments\Domain\Payment\PaymentExceedsOutstanding;
use App\Modules\Payments\Domain\Payment\PaymentMethodRef;
use App\Modules\Payments\Domain\Payment\PaymentNotSettled;
use App\Modules\Payments\Domain\Payment\PaymentOutflow;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\PaymentStateMachine;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Payments\Domain\Payment\RefundReferenceReused;
use App\Modules\Payments\Domain\Payment\RefundTooLarge;
use App\Modules\Payments\Domain\UnknownGatewayObject;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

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
    /** The provider of the event being synced, while one is (see syncFromProvider()). */
    private ?string $syncProvider = null;

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly GatewayFactory $gateways,
        private readonly GatewayProviders $providers,
        private readonly BillingDocuments $documents,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly CurrentActor $actors,
        private readonly PaymentStateMachine $machine,
        private readonly GatewayObjectOwners $owners,
        private readonly PaymentRows $rows,
        private readonly Customers $customers,
        // Named apart from `$tenants` above (`TenantContext`, the bound
        // tenant's id) — this answers a different question, whether that
        // tenant has left.
        private readonly Tenants $tenantStanding,
        private readonly GatewayCustomerReferences $gatewayCustomers,
        private readonly ActionLinks $actionLinks,
        private readonly MerchantPaymentMethods $merchantMethods,
    ) {}

    public function storePaymentMethod(
        string $customerId,
        string $gatewayToken,
        ?string $brand = null,
        ?string $lastFour = null,
        ?string $cardCountry = null,
        ?int $expMonth = null,
        ?int $expYear = null,
        ?string $provider = null,
    ): PaymentMethodRef {
        // One transaction, under the customer's share lock: a card stored for
        // somebody being forgotten would put a brand and last four back onto
        // the record the forget just emptied (M6.6a).
        return $this->database->connection()->transaction(function () use ($customerId, $gatewayToken, $brand, $lastFour, $cardCountry, $expMonth, $expYear, $provider): PaymentMethodRef {
            $this->customers->assertWritable($customerId);
            // No new card on an account the owner switched off (HUMAN-QUEUE #71 b).
            $this->assertTakesNewCharges($provider);

            return $this->storePaymentMethodUnguarded($customerId, $gatewayToken, $brand, $lastFour, $cardCountry, $expMonth, $expYear, $provider);
        });
    }

    private function storePaymentMethodUnguarded(string $customerId, string $gatewayToken, ?string $brand, ?string $lastFour, ?string $cardCountry = null, ?int $expMonth = null, ?int $expYear = null, ?string $provider = null): PaymentMethodRef
    {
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
            // The gateway that tokenised it: renewals charge the card there,
            // whatever the tenant's active gateway is by then.
            'provider' => $provider ?? $this->providerName(),
            'brand' => $brand,
            'last_four' => $lastFour,
            'card_country' => $cardCountry !== null && preg_match('/^[A-Z]{2}$/', $cardCountry) === 1 ? $cardCountry : null,
            // Only a sane month and year; a nonsense pair is stored as unknown.
            'exp_month' => $expMonth !== null && $expYear !== null && $expMonth >= 1 && $expMonth <= 12 && $expYear >= 1000 && $expYear <= 9999 ? $expMonth : null,
            'exp_year' => $expMonth !== null && $expYear !== null && $expMonth >= 1 && $expMonth <= 12 && $expYear >= 1000 && $expYear <= 9999 ? $expYear : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'payment_method.stored',
            resourceType: 'payment_method',
            resourceId: $id,
            actor: $this->actors->actor(),
            // Brand and last four only — NOT the expiry (D1): it is stored on
            // the row, and stays out of the audit. The audit log is read by
            // support, and what support needs is "which card", not the card.
            changes: ['customer_id' => $customerId, 'brand' => $brand, 'last_four' => $lastFour],
        );

        // The search index finds a customer by a card's last four (M7.1): the
        // customer's id, nothing about the card.
        $this->outbox->record(new OutboxEvent('payment_method.stored', ['customer_id' => $customerId]));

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
        // HUMAN-QUEUE #80 review (PR #100), SHOULD #2: EVERY charge passes
        // through this guard, on-session or off — not only the off-session
        // path. An on-session payment is the customer's own action, but it
        // still moves new money for a tenant the owner decided has left;
        // only a REFUND or a CREDIT stays untouched, because those give
        // money back rather than take it.
        $this->assertTenantActive();

        return $this->collect($billingDocumentId, $paymentMethodId, offSession: false);
    }

    public function chargeOffSession(string $billingDocumentId, string $paymentMethodId): PaymentRef
    {
        // HUMAN-QUEUE #80 review (PR #100), (1c): the ONE choke point every
        // charge passes through, present and future — `RunBillingCycle` and
        // `RunDunning` already skip an offboarded tenant before reaching
        // here, but a direct caller (the token order API, today) must not
        // reach the provider either.
        //
        // Also the answer to a TOCTOU a reviewer could otherwise raise: the
        // billing cycle and the dunning run each check `isOffboarded()`
        // exactly ONCE, at the top of their own pass, and a tenant could be
        // offboarded a moment later, mid-pass. This is where that race ends
        // regardless — the step that actually asks the provider for money
        // refuses on its OWN, current read of the tenant's standing.
        $this->assertTenantActive();

        return $this->collect($billingDocumentId, $paymentMethodId, offSession: true);
    }

    public function retryWith(string $paymentId, string $paymentMethodId): PaymentRef
    {
        // Unreachable from any route today (no caller builds the admin
        // "retry" HUMAN-QUEUE #80's own text names) — guarded anyway, for
        // the day it is, and for the same reason `chargeOffSession` is.
        $this->assertTenantActive();

        // A retry opens a new intent: new money, refused on a switched-off
        // account before anything is claimed or cancelled (PR #87 review) —
        // the account of the gateway that holds the card.
        $this->assertTakesNewCharges($this->providerOfMethod($paymentMethodId));

        $payment = $this->find($paymentId);

        if ($payment->state->isFinal()) {
            throw ForbiddenPaymentTransition::between(
                $payment->state,
                PaymentState::Processing,
                'a settled or ended payment is answered with a refund or a new payment, not a retry',
            );
        }

        // Only where nothing is in flight. `requires_action` has a live
        // challenge the customer can still finish and `processing` may already
        // have the money moving — a second attempt from either is two live
        // intents against one invoice, and the customer pays twice if they go
        // back to the first one. `unknown` is the same problem with less
        // information.
        // Only from a DECLINE. `requires_confirmation` is where a payment
        // waits while it is being confirmed — possibly by another worker
        // right now — and the conditional update below, from that state to
        // itself, would let two retries through, each under its own key.
        if ($payment->state !== PaymentState::RequiresPaymentMethod) {
            throw ForbiddenPaymentTransition::between(
                $payment->state,
                PaymentState::Processing,
                'another attempt is only safe while nothing is in flight',
            );
        }

        $method = $this->method($paymentMethodId);

        if (! $method->isUsable()) {
            throw new InvalidArgumentException(
                "Payment method {$paymentMethodId} was detached and cannot be charged."
            );
        }

        if ($method->customerId !== $payment->customerId) {
            // Another customer's card. The RLS keeps this inside one tenant;
            // inside a tenant, nothing else would notice.
            throw new InvalidArgumentException(
                "Payment method {$paymentMethodId} belongs to a different customer."
            );
        }

        $offSession = $payment->mandateId !== null;
        $mandate = null;

        if ($offSession) {
            $mandate = $this->liveMandate($paymentMethodId);

            if ($mandate === null) {
                throw NoMandate::forMethod($paymentMethodId);
            }
        }

        // Not while an earlier attempt is still in doubt. Its answer may be a
        // charge — a process that died between the provider and the write —
        // and a retry carries a NEW key, which the provider treats as a new
        // charge.
        $inDoubt = $this->table('payment_attempts')
            ->where('payment_id', $paymentId)
            ->whereIn('state', [PaymentState::Processing->value, PaymentState::Unknown->value])
            ->exists();

        if ($inDoubt) {
            throw ForbiddenPaymentTransition::between(
                $payment->state,
                PaymentState::Processing,
                'an earlier attempt on this payment is still in doubt',
            );
        }

        $now = Date::now();

        // CLAIMED BEFORE THE PROVIDER IS ASKED: out of the state a retry is
        // taken from, into the one a payment waits in while it is being
        // confirmed. Conditional, so of two retries racing only one gets
        // through; and a retry that dies after the provider answered leaves
        // the payment in doubt — returned as it is by the next collection,
        // never retried under yet another key.
        $claimed = $this->table('payments')
            ->where('id', $paymentId)
            ->where('state', $payment->state->value)
            ->update([
                'state' => PaymentState::RequiresConfirmation->value,
                'payment_method_id' => $paymentMethodId,
                'mandate_id' => $mandate?->id,
                'failure_code' => null,
                // Off the old intent at once: a `payment_intent.canceled` for
                // it, arriving while the new attempt is at the provider, must
                // be read as a superseded ATTEMPT's news, not the payment's —
                // pointed at the old intent, the webhook closed the payment,
                // the new charge's success had nowhere to land, and the next
                // rung charged again. The attempt row keeps the reference.
                'gateway_reference' => null,
                'updated_at' => $now,
            ]);

        if ($claimed !== 1) {
            throw ForbiddenPaymentTransition::between(
                $payment->state,
                PaymentState::Processing,
                'another attempt on this payment started first',
            );
        }

        // The earlier intent is CANCELLED at the provider before a new one is
        // opened (HUMAN-QUEUE #30). Left open, a payment page the customer
        // abandoned could still confirm it — two charges for one invoice, and
        // the double-settlement alarm the only thing that notices. After the
        // claim, so of two racing retries only the one holding the payment
        // asks the provider. Keyed by the old intent AND this retry's place
        // in the history: a refusal the provider cached for one retry must
        // not answer the next one for a day.
        if ($payment->gatewayReference !== null) {
            $oldReference = $payment->gatewayReference;
            $ordinal = $this->table('payment_attempts')->where('payment_id', $paymentId)->count();

            try {
                // The claim's own moment too: a cancel refused and given back
                // leaves the attempt count unmoved, and the next retry must
                // not be answered with the provider's cached refusal.
                $cancelled = $this->gatewayFor($oldReference)->cancelPaymentIntent($oldReference, 'supersede:'.$oldReference.':'.$ordinal.':'.$now->getTimestamp());
            } catch (Throwable $e) {
                // Not answered — an account refused, a network gone. The claim
                // is given back rather than left holding a payment nothing can
                // retry or pay.
                $this->giveBackClaim($paymentId, $payment);

                throw $e;
            }

            if ($cancelled->status === PaymentIntentStatus::Succeeded) {
                // The old intent was paid meanwhile — the customer went back to
                // the page. That IS the payment, on THAT card and mandate: the
                // claim's card is put back before it is settled, and no second
                // charge is made.
                $this->giveBackClaim($paymentId, $payment, keepClaimed: true);
                $this->markSuperseded($paymentId, $oldReference, PaymentState::Succeeded);

                try {
                    $this->settleFromCancel($paymentId, $this->find($paymentId), $cancelled);
                } catch (ConcurrentPaymentChange $e) {
                    // The old intent's own webhook settled it first. That is
                    // the same outcome, reached by another path — not an error.
                    $settled = $this->find($paymentId);

                    if (! $settled->state->isSettled()) {
                        throw $e;
                    }

                    // But it settled the row while it still carried the
                    // claim's card: the money came from the OLD one, and a
                    // chargeback defence reads this row.
                    $this->table('payments')
                        ->where('id', $paymentId)
                        ->where('gateway_reference', $oldReference)
                        ->update([
                            'payment_method_id' => $payment->paymentMethodId,
                            'mandate_id' => $payment->mandateId,
                            'updated_at' => Date::now(),
                        ]);
                }

                return $this->find($paymentId);
            }

            if ($cancelled->status !== PaymentIntentStatus::Canceled) {
                // Neither cancelled nor paid — processing, or refused. A new
                // intent now would be the second live one: the claim is given
                // back exactly as it was, and the retry waits.
                $this->giveBackClaim($paymentId, $payment);

                throw new GatewayWouldNotCancel($paymentId, $cancelled->failureCode ?? $cancelled->status->value);
            }

            $this->markSuperseded($paymentId, $oldReference, PaymentState::Canceled);
        }

        return $this->attempt($paymentId, $method, $mandate, $payment->amount, $payment->customerId, $offSession);
    }

    /**
     * Puts a retry's claim back the way it found the payment: its state (or
     * still claimed, when the caller settles from here), its card, its
     * mandate, its failure and its intent.
     */
    private function giveBackClaim(string $paymentId, PaymentRef $payment, bool $keepClaimed = false): void
    {
        $this->table('payments')
            ->where('id', $paymentId)
            ->where('state', PaymentState::RequiresConfirmation->value)
            ->update([
                'state' => $keepClaimed ? PaymentState::RequiresConfirmation->value : $payment->state->value,
                'payment_method_id' => $payment->paymentMethodId,
                'mandate_id' => $payment->mandateId,
                'failure_code' => $keepClaimed ? null : $payment->failureCode,
                'gateway_reference' => $payment->gatewayReference,
                'updated_at' => Date::now(),
            ]);
    }

    /**
     * The superseded attempt's end, written on its own row and audited: a
     * chargeback defence reads which intent we cancelled, when, and why.
     */
    private function markSuperseded(string $paymentId, string $oldReference, PaymentState $state): void
    {
        $this->database->connection()->transaction(function () use ($paymentId, $oldReference, $state): void {
            $attemptId = $this->table('payment_attempts')
                ->where('payment_id', $paymentId)
                ->where('gateway_reference', $oldReference)
                ->orderByDesc('ordinal')
                ->value('id');

            if ($attemptId !== null) {
                $this->table('payment_attempts')->where('id', $attemptId)->update([
                    'state' => $state->value,
                    'updated_at' => Date::now(),
                ]);
            }

            $this->audit->record(
                action: 'payment.attempt_superseded',
                resourceType: 'payment',
                resourceId: $paymentId,
                actor: $this->actors->actor(),
                changes: [
                    'attempt_id' => $attemptId === null ? null : (string) $attemptId,
                    'outcome' => $state->value,
                ],
            );
        });
    }

    public function cancel(string $paymentId, string $reason): PaymentRef
    {
        $payment = $this->find($paymentId);

        if ($payment->state->isFinal()) {
            throw ForbiddenPaymentTransition::between($payment->state, PaymentState::Canceled, $reason);
        }

        if ($payment->state === PaymentState::Unknown) {
            // Releasing the document here is how it gets paid a second time.
            throw ForbiddenPaymentTransition::between(
                $payment->state,
                PaymentState::Canceled,
                'the outcome of the last attempt is not known yet',
            );
        }

        $this->machine->assert($payment->state, PaymentState::Canceled, $reason);

        if ($payment->gatewayReference !== null) {
            // The provider first, and this is the opposite order from
            // detaching a card — deliberately. Detaching is about stopping
            // ourselves, so our row is what matters. Cancelling is about
            // stopping *them*: releasing the document locally while a 3DS
            // challenge is still live means a customer who finishes it pays
            // for an invoice somebody has already collected.
            //
            // Derived from the payment, so a repeated job cancels the same
            // intent rather than asking twice.
            $result = $this->gatewayFor($payment->gatewayReference)->cancelPaymentIntent(
                $payment->gatewayReference,
                'cancel:'.$paymentId,
            );

            if ($result->status === PaymentIntentStatus::Succeeded) {
                // The customer finished the challenge while we were asking for
                // it to be cancelled. That refusal is the most important thing
                // the provider will ever tell us about this payment, and
                // dropping it left the money at the provider, the document
                // open for ever and the payment stuck in a state no other
                // path could move — not even the unknown-outcome list.
                $this->settleFromCancel($paymentId, $payment, $result);

                return $this->find($paymentId);
            }

            if ($result->status !== PaymentIntentStatus::Canceled) {
                throw new GatewayWouldNotCancel($paymentId, $result->failureCode ?? $result->status->value);
            }
        }

        $now = Date::now();

        $this->database->connection()->transaction(function () use ($paymentId, $payment, $reason, $now): void {
            $moved = $this->table('payments')
                ->where('id', $paymentId)
                ->where('state', $payment->state->value)
                ->update([
                    'state' => PaymentState::Canceled->value,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                throw new ConcurrentPaymentChange($paymentId, $payment->state);
            }

            $this->audit->record(
                action: 'payment.canceled',
                resourceType: 'payment',
                resourceId: $paymentId,
                actor: $this->actors->actor(),
                changes: ['reason' => $reason, 'from' => $payment->state->value],
            );

            // In the same transaction as the state it describes — the whole
            // point of the outbox. Written after a failed announcement, the
            // payment is cancelled, the document free, and nobody told.
            $this->outbox->record(new OutboxEvent('payment.canceled', [
                'payment_id' => $paymentId,
                'billing_document_id' => $payment->billingDocumentId,
                'customer_id' => $payment->customerId,
                'reason' => $reason,
            ]));
        });

        return $this->find($paymentId);
    }

    /**
     * Records a payment that settled while we were trying to cancel it.
     */
    private function settleFromCancel(string $paymentId, PaymentRef $payment, CancelResult $result): void
    {
        $now = Date::now();

        $this->database->connection()->transaction(function () use ($paymentId, $payment, $result, $now): void {
            $moved = $this->table('payments')
                ->where('id', $paymentId)
                ->where('state', $payment->state->value)
                ->update([
                    'state' => PaymentState::Succeeded->value,
                    'gateway_reference' => $result->reference,
                    'failure_code' => null,
                    'settled_at' => $now,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                // The row moved under us. Going on would mark the document
                // paid and announce a settlement against a payment that now
                // says something else — an invoice collected beside a failed
                // payment, and an audit row for a transition that never
                // happened.
                throw new ConcurrentPaymentChange($paymentId, $payment->state);
            }

            $this->audit->record(
                action: 'payment.succeeded',
                resourceType: 'payment',
                resourceId: $paymentId,
                actor: $this->actors->actor(),
                changes: [
                    'from' => $payment->state->value,
                    'learned_from' => 'a cancellation the provider refused',
                ],
            );
        });

        $this->recordSettlement($this->find($paymentId));
    }

    public function refund(string $paymentId, Money $amount, string $reasonCode, string $reference): RefundRef
    {
        // The caller's name for this refund, and the whole of what makes a
        // retry safe. The unique index on it is what decides, not this read:
        // two workers retrying the same refund is exactly when it matters.
        $this->assertReference($reference);
        $this->assertReasonCode($reasonCode);

        $key = 'refund:'.$paymentId.':'.$reference;

        $existing = $this->table('refunds')->where('idempotency_key', $key)->first();

        if ($existing !== null) {
            $known = $this->refundFrom($existing);

            if ($known->amount->amountMinor !== $amount->amountMinor
                || $known->amount->currency->code !== $amount->currency->code) {
                // The same name for a different refund. Returning the old one
                // reports success for money that never moved; the caller sees
                // a RefundRef and believes twenty thousand went back when a
                // thousand did.
                throw new RefundReferenceReused($reference, $known->amount, $amount);
            }

            if ($known->state !== PaymentState::Unknown) {
                return $known;
            }

            // We never learned what happened to it. Asking again with the
            // *same* key is the only safe move: the provider answers with the
            // original refund if it exists, and makes one if it does not.
            // Forcing the caller onto a fresh reference — which is what
            // returning this row does — sends the money back twice.
            return $this->askAgain($known, $paymentId);
        }

        // The row first, then the call. A gateway call made before anything is
        // written leaves no trace when the write fails afterwards: the money
        // has gone back and the next attempt, with a fresh key, sends it back
        // again.
        try {
            [$refundId, $key] = $this->database->connection()->transaction(
                function () use ($paymentId, $amount, $reasonCode, $reference): array {
                    // Held, so two parallel partial refunds cannot both read zero
                    // already-refunded and both go out.
                    $locked = $this->table('payments')->where('id', $paymentId)->lockForUpdate()->first();

                    if ($locked === null) {
                        throw new InvalidArgumentException("No payment {$paymentId} in this tenant.");
                    }

                    $payment = $this->paymentFrom($locked);

                    if (! $payment->state->isSettled()) {
                        throw PaymentNotSettled::of($paymentId, $payment->state);
                    }

                    if ($amount->currency->code !== $payment->amount->currency->code) {
                        throw new InvalidArgumentException(
                            "A refund in {$amount->currency->code} cannot be taken from a payment in "
                            ."{$payment->amount->currency->code}."
                        );
                    }

                    $this->assertRefundable($payment, $amount);

                    // From the caller's own name for the operation, not from how
                    // many rows happen to exist. The row count changes when a
                    // previous attempt left a row behind, so a retry would get a
                    // fresh key and the provider would refund again.
                    $ordinal = (int) $this->table('refunds')->where('payment_id', $paymentId)->max('ordinal') + 1;
                    $id = (string) Str::uuid();
                    $key = 'refund:'.$paymentId.':'.$reference;
                    $now = Date::now();

                    // The index decides, not the read above: two workers
                    // retrying the same refund is exactly when this matters.
                    $this->table('refunds')->insert([
                        'id' => $id,
                        'tenant_id' => $this->tenants->id(),
                        'payment_id' => $paymentId,
                        'ordinal' => $ordinal,
                        'idempotency_key' => $key,
                        'amount_minor' => $amount->amountMinor,
                        'currency' => $amount->currency->code,
                        // Written as in flight, not as done: what the provider
                        // says decides that, and it has not been asked yet.
                        'state' => PaymentState::Processing->value,
                        'reason_code' => $reasonCode,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    return [$id, $key];
                }
            );
        } catch (UniqueConstraintViolationException) {
            // Somebody else wrote this refund between the read and the insert.
            // Theirs is the one that exists; asking the provider again with
            // the same key would be a question, not a second refund, but the
            // row to answer from is now theirs.
            $winner = $this->table('refunds')->where('idempotency_key', $key)->first();

            if ($winner === null) {
                throw new RuntimeException(
                    "Refund {$key} collided with one that is no longer there."
                );
            }

            return $this->refundFrom($winner);
        }

        $paymentReference = $this->find($paymentId)->gatewayReference;

        if ($paymentReference === null) {
            // An empty string would go out as the payment's identifier, and
            // the provider's answer would be about nothing.
            throw new RuntimeException(
                "Payment {$paymentId} has no gateway reference, so there is nothing to refund against."
            );
        }

        try {
            $result = $this->gatewayFor($paymentReference)->refund(new RefundRequest(
                paymentReference: $paymentReference,
                amount: $amount,
                idempotencyKey: $key,
                reason: $reasonCode,
            ));
        } catch (GatewayContradiction $e) {
            // The heaviest financial fact this system can learn — the provider
            // did something other than what we asked — and until now the only
            // trace of it was a stack trace. The row stays `processing`, which
            // holds the ceiling closed, but somebody has to be able to find
            // out that it happened without reading a log.
            $this->recordContradiction($refundId, $paymentId, $amount, $reasonCode, $e);

            throw $e;
        }

        $this->recordRefundOutcome($refundId, $paymentId, $amount, $reasonCode, $result);

        return $this->refundFrom($this->table('refunds')->where('id', $refundId)->first());
    }

    /**
     * Leaves a durable trace of a provider that answered something else.
     */
    private function recordContradiction(
        string $refundId,
        string $paymentId,
        Money $amount,
        string $reasonCode,
        GatewayContradiction $contradiction,
    ): void {
        $this->database->connection()->transaction(function () use (
            $refundId, $paymentId, $amount, $reasonCode, $contradiction
        ): void {
            $this->audit->record(
                action: 'payment.refund_contradicted',
                resourceType: 'payment',
                resourceId: $paymentId,
                actor: $this->actors->actor(),
                changes: [
                    'refund_id' => $refundId,
                    'amount_minor' => $amount->amountMinor,
                    'currency' => $amount->currency->code,
                    'reason_code' => $reasonCode,
                    // The adapter's sentence, which names both figures. It
                    // carries no provider identifiers and no card data.
                    'detail' => $contradiction->getMessage(),
                ],
            );

            $this->outbox->recordOnce(
                new OutboxEvent('payment.refund_contradicted', [
                    'payment_id' => $paymentId,
                    'refund_id' => $refundId,
                    'amount_minor' => $amount->amountMinor,
                    'currency' => $amount->currency->code,
                ]),
                'payment.refund_contradicted:'.$refundId,
            );
        });
    }

    /**
     * Writes down what the provider said about a refund.
     */
    private function recordRefundOutcome(
        string $refundId,
        string $paymentId,
        Money $amount,
        string $reasonCode,
        RefundResult $result,
    ): void {
        $state = $this->stateFrom($result->status);
        $now = Date::now();

        $this->database->connection()->transaction(function () use (
            $refundId, $paymentId, $amount, $reasonCode, $result, $state, $now
        ): void {
            $this->table('refunds')->where('id', $refundId)->update([
                'state' => $state->value,
                // The mapped code, not a constant: a throttled refund and one
                // the provider has already made are both "failed" otherwise,
                // and only the first is worth trying again.
                'failure_code' => $result->failureCode,
                'gateway_reference' => $result->reference === '' ? null : $result->reference,
                // The provider's clock where it gave one. On the create path
                // it does not, and there our own is within a round trip of the
                // truth; the path that matters is the query-back below, which
                // a webhook drives through a queue and possibly a replay.
                'refunded_at' => $state->isSettled() ? ($result->settledAt ?? $now) : null,
                'updated_at' => $now,
            ]);

            $this->owners->claim($result->reference, GatewayObjectKind::Refund, $this->providerOfPayment($paymentId));

            $this->audit->record(
                action: 'payment.refund_'.$state->value,
                resourceType: 'payment',
                resourceId: $paymentId,
                actor: $this->actors->actor(),
                changes: [
                    'refund_id' => $refundId,
                    'amount_minor' => $amount->amountMinor,
                    'currency' => $amount->currency->code,
                    'reason_code' => $reasonCode,
                    'state' => $state->value,
                    'failure_code' => $result->failureCode,
                ],
            );

            if ($state->isSettled()) {
                // Only when the money actually went back. Emitted regardless,
                // the ledger books a reversal against a refund that never
                // happened.
                $this->outbox->recordOnce(
                    new OutboxEvent('payment.refunded', [
                        'payment_id' => $paymentId,
                        // The document whose refund liability this pays (ADR 0011).
                        'ledger_billing_document_id' => $this->find($paymentId)->billingDocumentId,
                        'refund_id' => $refundId,
                        'amount_minor' => $amount->amountMinor,
                        'currency' => $amount->currency->code,
                        'reason_code' => $reasonCode,
                        'state' => $state->value,
                        // The quotation of the day the money went back — and
                        // the one a later reversal converts at, so a refund
                        // that comes back leaves no forint residue (#37).
                        'ledger_fx_as_of' => ($result->settledAt ?? $now)->toIso8601String(),
                    ]),
                    'payment.refunded:'.$refundId,
                );

                return;
            }

            if ($state === PaymentState::Unknown) {
                // Neither done nor failed. Announced as failed it drops out of
                // the refundable ceiling and the next attempt sends the money
                // a second time.
                // Once per refund, not once per question. Every re-ask would
                // otherwise raise the alarm again, and a consumer that acts on
                // it would act repeatedly.
                $this->outbox->recordOnce(
                    new OutboxEvent('payment.refund_outcome_unknown', [
                        'payment_id' => $paymentId,
                        'refund_id' => $refundId,
                        'amount_minor' => $amount->amountMinor,
                        'currency' => $amount->currency->code,
                    ]),
                    'payment.refund_outcome_unknown:'.$refundId,
                );

                return;
            }

            $this->outbox->recordOnce(
                new OutboxEvent('payment.refund_failed', [
                    'payment_id' => $paymentId,
                    'refund_id' => $refundId,
                    'amount_minor' => $amount->amountMinor,
                    'currency' => $amount->currency->code,
                    'reason_code' => $reasonCode,
                    'state' => $state->value,
                    'failure_code' => $result->failureCode,
                ]),
                'payment.refund_failed:'.$refundId,
            );
        });
    }

    /**
     * Asks the provider what became of a refund whose outcome we never learned.
     *
     * A question, not another attempt. Re-posting the create endpoint looked
     * like a question while the provider's idempotency key was alive — Stripe
     * expires those after a day — and became a second refund the moment it
     * was not. Worse, it read the answer with create semantics: a 4xx there
     * means "the request was rejected and nothing was taken", while the same
     * 4xx on a question (`charge_already_refunded`) is the strongest possible
     * proof that the money *did* go back.
     *
     * An unknown refund moves only on evidence. No evidence leaves it unknown,
     * which holds the ceiling closed and keeps the money from going twice.
     */
    private function askAgain(RefundRef $refund, string $paymentId): RefundRef
    {
        $paymentReference = $this->find($paymentId)->gatewayReference;

        if ($paymentReference === null) {
            return $refund;
        }

        $found = $this->gatewayFor($paymentReference)->findRefund($paymentReference, $this->refundKey($refund), $refund->amount);

        if ($found === null) {
            // Either it never reached the provider, or we could not ask. Both
            // read the same from here, and neither is proof of anything.
            return $refund;
        }

        $state = $this->stateFrom($found->status);
        $now = Date::now();

        if ($state->isSettled() && $found->settledAt === null) {
            // This is the asynchronous path — a webhook, a queue, sometimes a
            // replay days later — so a missing provider moment here means the
            // refund is about to be dated by a clock that can be a month out.
            Log::warning('The provider did not say when a refund settled; using our own clock.', [
                'refund_id' => $refund->id,
                'payment_id' => $paymentId,
            ]);
        }

        // HUMAN-QUEUE #37: a refund that had gone out and now failed is money
        // that CAME BACK, not a refund that never happened. Its first date
        // stays — the provider's ledger keeps that movement — and the return
        // is a movement of its own, which the ledger books back.
        //
        // Two ways to know the money moved first: we had it `succeeded`, or
        // the provider says it booked the failure against a movement it had
        // made — a refund still pending here that failed after the provider
        // had already taken the money (PR #84 review). Only the first was ever
        // booked in our ledger, so only the first is booked back.
        $failed = $state->isFinal() && ! $state->isSettled();
        // `succeeded` means booked because both paths that write it record
        // `payment.refunded` in the same transaction; a third path that did
        // not would break this silently.
        $wasBooked = $refund->state === PaymentState::Succeeded;
        $reversed = $failed && ($wasBooked || $found->reversedAt !== null);
        $refundedFor = $refund->refundedAt ?? $found->settledAt ?? $now;

        if ($reversed && $refund->refundedAt === null && $found->settledAt === null) {
            Log::warning('The provider did not say when a refund that came back had gone out; using our own clock.', [
                'refund_id' => $refund->id,
                'payment_id' => $paymentId,
            ]);
        }

        if ($reversed && $found->reversedAt === null) {
            Log::warning('The provider did not say when a refund came back; using our own clock.', [
                'refund_id' => $refund->id,
                'payment_id' => $paymentId,
            ]);
        }

        if ($this->table('refunds')->where('id', $refund->id)->whereNotNull('reversed_at')->exists()) {
            // Came back already: final. A replayed failure changes nothing,
            // and clearing either date would erase both movements the
            // provider's ledger still holds. A SETTLED answer now contradicts
            // what we booked — the 1100 D / 2400 C stands — so it is raised
            // for a person, not written over.
            if ($state->isSettled()) {
                Log::warning('The provider reports a refund settled that had already come back; nothing written.', [
                    'refund_id' => $refund->id,
                    'payment_id' => $paymentId,
                ]);
            }

            return $this->refundFrom($this->table('refunds')->where('id', $refund->id)->first());
        }

        $this->database->connection()->transaction(function () use ($refund, $found, $state, $now, $reversed, $wasBooked, $refundedFor): void {
            $written = $this->table('refunds')->where('id', $refund->id)
                // Two workers on one reversal: the date is written once.
                ->when($reversed, fn (Builder $query) => $query->whereNull('reversed_at'))
                ->update([
                    'state' => $state->value,
                    'gateway_reference' => $found->reference === '' ? null : $found->reference,
                    // A RECONCILIATION date, not a booking fact: a pending refund
                    // that the provider moved and then failed has one, and the
                    // ledger never booked it.
                    'refunded_at' => $state->isSettled() ? ($found->settledAt ?? $now) : ($reversed ? $refundedFor : null),
                    // The provider's own moment for the failure's balance
                    // transaction; our clock only where it did not give one.
                    'reversed_at' => $reversed ? ($found->reversedAt ?? $now) : null,
                    // Cleared when it settled, kept otherwise: a settled refund
                    // carrying the reason its first attempt went unanswered is the
                    // kind of stale field a reconciliation reads and believes.
                    'failure_code' => $state->isSettled() ? null : $this->refundFailureCode($refund->id),
                    'updated_at' => $now,
                ]);

            // The reference may be the first one we have ever seen for this
            // refund: a timeout leaves us with our own id only, and the answer
            // to the question is where the provider's finally arrives.
            $this->owners->claim($found->reference, GatewayObjectKind::Refund, $this->providerOfPayment($refund->paymentId));

            if ($state->isSettled()) {
                $this->outbox->recordOnce(
                    new OutboxEvent('payment.refunded', [
                        'payment_id' => $refund->paymentId,
                        // The document whose refund liability this pays (ADR 0011).
                        'ledger_billing_document_id' => $this->find($refund->paymentId)->billingDocumentId,
                        'refund_id' => $refund->id,
                        'amount_minor' => $refund->amount->amountMinor,
                        'currency' => $refund->amount->currency->code,
                        'reason_code' => $refund->reasonCode,
                        'state' => $state->value,
                        'ledger_fx_as_of' => ($found->settledAt ?? $now)->toIso8601String(),
                    ]),
                    'payment.refunded:'.$refund->id,
                );

                return;
            }

            if ($reversed && $wasBooked) {
                $first = $this->outbox->recordOnce(
                    new OutboxEvent('payment.refund_reversed', [
                        'payment_id' => $refund->paymentId,
                        // NO document link (A15 security review): the money becomes the
                        // customer's credit, settled on ANOTHER document — an exchange
                        // lot opened here on this one would never be consumed, and the
                        // revaluation would book a phantom on a settled liability.
                        // Whose credit it becomes (#93 b): Billing opens it on this.
                        'customer_id' => $this->find($refund->paymentId)->customerId,
                        'refund_id' => $refund->id,
                        'amount_minor' => $refund->amount->amountMinor,
                        'currency' => $refund->amount->currency->code,
                        // Back at the refund's own quotation, not today's: a
                        // reversal converted at another rate leaves a forint
                        // residue on 1100 and 2400 (the rule golden 18 set).
                        'ledger_fx_as_of' => $refundedFor->toIso8601String(),
                    ]),
                    'payment.refund_reversed:'.$refund->id,
                );

                if ($first) {
                    $this->audit->record(
                        action: 'payment.refund_reversed',
                        resourceType: 'refund',
                        resourceId: $refund->id,
                        actor: $this->actors->actor(),
                        changes: [
                            'payment_id' => $refund->paymentId,
                            'amount_minor' => $refund->amount->amountMinor,
                            'currency' => $refund->amount->currency->code,
                            'failure_code' => $this->refundFailureCode($refund->id),
                        ],
                    );
                }

                return;
            }

            if ($reversed && $written > 0) {
                // Not booked, but two money movements were written down — the
                // trail says so, once: the losing worker wrote nothing.
                $this->audit->record(
                    action: 'payment.refund_moved_and_failed',
                    resourceType: 'refund',
                    resourceId: $refund->id,
                    actor: $this->actors->actor(),
                    changes: [
                        'payment_id' => $refund->paymentId,
                        'refunded_at' => $refundedFor->toIso8601String(),
                        'reversed_at' => ($found->reversedAt ?? $now)->toIso8601String(),
                    ],
                );
            }

            if ($state->isFinal()) {
                // The doubt is resolved in the other direction, and that has
                // to be audible too. Silent, the alarm raised when the outcome
                // went unknown never closes: an operator keeps seeing an open
                // question about a refund that was decided long ago.
                $this->outbox->recordOnce(
                    new OutboxEvent('payment.refund_failed', [
                        'payment_id' => $refund->paymentId,
                        'refund_id' => $refund->id,
                        'amount_minor' => $refund->amount->amountMinor,
                        'currency' => $refund->amount->currency->code,
                        'reason_code' => $refund->reasonCode,
                        'state' => $state->value,
                        'failure_code' => $this->refundFailureCode($refund->id),
                    ]),
                    'payment.refund_failed:'.$refund->id,
                );
            }
        });

        return $this->refundFrom($this->table('refunds')->where('id', $refund->id)->first());
    }

    private function refundFailureCode(string $refundId): ?string
    {
        $code = $this->table('refunds')->where('id', $refundId)->value('failure_code');

        return $code === null ? null : (string) $code;
    }

    private function refundKey(RefundRef $refund): string
    {
        return (string) $this->table('refunds')->where('id', $refund->id)->value('idempotency_key');
    }

    /**
     * A coded reason, not a sentence.
     *
     * It travels to the provider's metadata, into the audit log and onto the
     * outbox. Free text on any of those routes is the leak HUMAN-QUEUE #10 is
     * about, and the reference beside it is validated for the same reason.
     */
    private function assertReasonCode(string $reasonCode): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $reasonCode) !== 1) {
            throw new InvalidArgumentException(
                'A refund reason is a code: up to 40 characters of lower-case letters, digits and '
                .'underscores. A person\'s words belong in a note with a retention rule, not here.'
            );
        }
    }

    /**
     * The caller's name for a refund, which is what makes a retry safe.
     */
    private function assertReference(string $reference): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/', $reference) !== 1) {
            // An empty one collapses every refund on a payment into the same
            // key, so the second — for a different amount — silently returns
            // the first: no exception, no event, no money. A long one breaks
            // the column.
            throw new InvalidArgumentException(
                'A refund reference names the operation the caller means: 1 to 64 characters of '
                .'letters, digits and . _ : -, starting with a letter or digit.'
            );
        }
    }

    /**
     * How much of this payment may still be given back.
     *
     * Against everything already committed, not against the payment alone:
     * three refunds that each fit inside it add up to more than was ever
     * taken. `requires_action` counts too — a refund waiting on the provider
     * is money on its way out, and leaving it uncounted is how the total
     * quietly exceeds the payment.
     *
     * A lost dispute is money already gone. Refunding on top of it hands the
     * same amount back twice, once through the card network and once through
     * us.
     */
    private function assertRefundable(PaymentRef $payment, Money $amount): void
    {
        $alreadyGone = $this->committedOutflow($payment);

        if ($alreadyGone->amountMinor + $amount->amountMinor > $payment->amount->amountMinor) {
            throw RefundTooLarge::of($amount, $alreadyGone, $payment->amount);
        }
    }

    /**
     * Everything on its way back out of this payment, by either route.
     *
     * Refunds we chose and disputes we lost are the same money leaving, and
     * counting only one of them lets the other take the amount a second time.
     * `requires_action` and `unknown` refunds count too: money on its way out
     * that has not landed is still spoken for.
     */
    private function committedOutflow(PaymentRef $payment): Money
    {
        $committed = (int) $this->table('refunds')
            ->where('payment_id', $payment->id)
            // Succeeded, plus the in-flight states the admin screen shows
            // under the same name — one list, `PaymentOutflow` (an unknown
            // refund may well have gone out).
            ->whereIn('state', array_map(
                fn (PaymentState $state): string => $state->value,
                [PaymentState::Succeeded, ...PaymentOutflow::inFlightRefundStates()],
            ))
            ->sum('amount_minor');

        // Every dispute the acquirer is holding money for, not only the lost
        // ones. `isWithheld()` says from `needs_response` onwards the money is
        // already out of our hands — refunding on top of that sends the same
        // amount back a second way, and by the time the dispute resolves both
        // have gone.
        $withheld = array_map(
            fn (DisputeState $state): string => $state->value,
            PaymentOutflow::withheldDisputeStates(),
        );

        $disputed = (int) $this->table('disputes')
            ->where('payment_id', $payment->id)
            ->whereIn('state', $withheld)
            ->sum('amount_minor');

        return Money::of($committed + $disputed, $payment->amount->currency);
    }

    public function usablePaymentMethodFor(string $customerId): ?string
    {
        // Not detached, and newest first: the card a customer added most
        // recently is the one they expect to be charged. A detached row stays
        // for the audit trail and must never be charged again — which is the
        // knowledge this method exists to keep in one place.
        $id = $this->table('payment_methods')
            ->where('customer_id', $customerId)
            ->whereNull('detached_at')
            // And a live mandate, because an off-session charge without one is
            // refused downstream anyway — and the refusal reaches dunning as a
            // failure of ours rather than as "this customer has to authorise
            // us again", which is what it actually is.
            ->whereExists(fn (Builder $query) => $query
                ->from('mandates')
                ->whereColumn('mandates.payment_method_id', 'payment_methods.id')
                ->whereNull('mandates.revoked_at'))
            // By the order they were written in, not by their timestamps.
            // Two cards stored in the same second — or in one request, or
            // under a frozen clock — carry the same created_at, and "the
            // newest" would then be whichever row the planner reached first.
            // Dunning asks this before every attempt: an answer that changes
            // between calls charges a different card each time.
            ->orderByDesc('sequence')
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    public function documentsWithMoneyInFlight(array $billingDocumentIds): array
    {
        if ($billingDocumentIds === []) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->table('payments')
            ->whereIn('billing_document_id', $billingDocumentIds)
            ->where('state', PaymentState::Processing->value)
            ->distinct()
            ->pluck('billing_document_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        return $ids;
    }

    public function retainsMoneyFor(string $billingDocumentId): bool
    {
        $payments = $this->table('payments')
            ->where('billing_document_id', $billingDocumentId)
            ->where('state', PaymentState::Succeeded->value)
            ->get(['id', 'amount_minor']);

        foreach ($payments as $payment) {
            $refunded = (int) $this->table('refunds')
                ->where('payment_id', $payment->id)
                ->where('state', PaymentState::Succeeded->value)
                ->sum('amount_minor');

            $lost = (int) $this->table('disputes')
                ->where('payment_id', $payment->id)
                ->where('state', DisputeState::Lost->value)
                ->sum('amount_minor');

            if ((int) $payment->amount_minor - $refunded - $lost > 0) {
                return true;
            }
        }

        return false;
    }

    public function mandateCountryFor(string $customerId): ?string
    {
        // The method that would be charged, not any method: evidence about
        // where the customer is has to come from the relationship being
        // billed, and a card detached last year says where they were then.
        $method = $this->usablePaymentMethodFor($customerId);

        return $method === null ? null : $this->liveMandate($method)?->acceptedCountry;
    }

    public function paymentMethodCountryFor(string $customerId): ?string
    {
        // The method that would be charged, as for the mandate country above.
        $method = $this->usablePaymentMethodFor($customerId);

        if ($method === null) {
            return null;
        }

        $country = $this->table('payment_methods')->where('id', $method)->value('card_country');

        return $country === null ? null : (string) $country;
    }

    public function forgetPaymentMethods(string $customerId): int
    {
        $unreached = 0;

        foreach ($this->table('payment_methods')->where('customer_id', $customerId)->pluck('id') as $id) {
            try {
                // Local first inside, provider second — a provider having a bad
                // minute must not keep the card chargeable here.
                $this->detachPaymentMethod((string) $id, 'customer_forgotten');
            } catch (GatewayCallFailed $e) {
                // Detached HERE already — the local write comes first inside
                // detachPaymentMethod — and only the provider missed it. Any
                // other failure is not caught: a card still chargeable here
                // must stop the forget, not be counted and walked past.
                $unreached++;

                Log::warning('ventPay could not detach a forgotten customer\'s card at the provider.', [
                    'payment_method_id' => (string) $id,
                    'exception' => $e::class,
                ]);
            }
        }

        $cleared = $this->table('payment_methods')
            ->where('customer_id', $customerId)
            ->where(fn (Builder $query) => $query->whereNotNull('brand')->orWhereNotNull('last_four')->orWhereNotNull('card_country')->orWhereNotNull('exp_month')->orWhereNotNull('exp_year'))
            ->update(['brand' => null, 'last_four' => null, 'card_country' => null, 'exp_month' => null, 'exp_year' => null, 'updated_at' => Date::now()]);

        $this->audit->record(
            action: 'payment_methods.forgotten',
            resourceType: 'customer',
            resourceId: $customerId,
            actor: $this->actors->actor(),
            changes: ['cleared' => $cleared, 'provider_unreached' => $unreached],
        );

        return $unreached;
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

        // Locally first, and this order is the whole guarantee. Calling the
        // provider first means a provider that is having a bad minute leaves
        // the card on file here — and .claude/rules/payments.md asks for the
        // opposite of that: a card refused as stolen must not be charged
        // again, and what stops us charging it is this row, not theirs.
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

        // The card's last four leave the search index (M7.1): the customer's id only.
        $this->outbox->record(new OutboxEvent('payment_method.detached', ['customer_id' => $method->customerId]));

        // V6b: the platform card is the source of every clone of it on a merchant's
        // account (#169 (b)); without the card there is no consent for those either —
        // revoked and detached, ForgetCustomer included (it detaches through here).
        $this->merchantMethods->revokeClonesOf($paymentMethodId, 'platform_card_detached');

        // Then the provider, whose failure is worth reporting and worth
        // retrying — but not worth un-detaching for.
        $this->gatewayOf($this->cardProvider($method->provider))->detachPaymentMethod($method->gatewayToken);
    }

    /**
     * Detaches after a refusal that says the card must never be used again.
     *
     * Separate from the public method for one reason: this runs inside a
     * payment that has already been recorded and announced. A provider error
     * here must not surface as the payment's result — the caller would see a
     * 500 after an operation that completed — so it is captured and put on the
     * outbox, where it can be retried by something whose job it is.
     */
    private function detachAfterRefusal(string $paymentMethodId, GatewayFailure $failure): void
    {
        try {
            $this->detachPaymentMethod($paymentMethodId, $failure->value);
        } catch (GatewayCallFailed $e) {
            // The local half already ran, so nothing here will charge the card
            // again. What is left is the provider's copy of the token, and
            // leaving that silently is how it comes back.
            $this->outbox->record(new OutboxEvent('payment_method.detach_failed', [
                'payment_method_id' => $paymentMethodId,
                'reason' => $failure->value,
                'gateway_failure' => $e->failure->value,
                'retryable' => $e->failure->isRetryable(),
            ]));
        }
    }

    public function openDispute(
        string $paymentId,
        string $gatewayReference,
        DisputeState $state,
        Money $amount,
        ?DisputeReason $reason = null,
        ?Carbon $respondBy = null,
        ?Carbon $openedAt = null,
        ?Carbon $resolvedAt = null,
    ): DisputeRef {
        $payment = $this->find($paymentId);

        if ($amount->currency->code !== $payment->amount->currency->code) {
            throw new InvalidArgumentException(
                "A dispute in {$amount->currency->code} cannot be raised against a payment in "
                ."{$payment->amount->currency->code}."
            );
        }

        // Against everything already gone, not against the payment alone. Two
        // lost disputes of the full amount, or a dispute on top of a refund,
        // each fit on their own and together send back twice what was taken —
        // and it is this figure the ledger reverses.
        //
        // Recorded either way, though. A dispute is not something we chose: it
        // is a card network telling us what it has already done, and refusing
        // it makes the webhook processor fail for ever while the deadline for
        // answering runs out. What the excess earns is an alarm, not a
        // rejection.
        $alreadyGone = $this->committedOutflow($payment);
        $exceedsPayment = $alreadyGone->amountMinor + $amount->amountMinor > $payment->amount->amountMinor;

        $existing = $this->table('disputes')->where('gateway_reference', $gatewayReference)->first();

        if ($existing !== null) {
            // The same dispute reported twice — which is what webhooks do —
            // is one row. Keyed by the provider's reference and not by the
            // payment, because one payment can be disputed more than once.
            return $this->disputeFrom($existing);
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        $claimed = true;

        $this->database->connection()->transaction(function () use (
            $id, $paymentId, $payment, $gatewayReference, $state, $amount, $reason, $respondBy,
            $openedAt, $resolvedAt, $exceedsPayment, $alreadyGone, $now, &$claimed
        ): void {
            try {
                // Narrow on purpose: the catch describes the dispute insert
                // and nothing else. Around the whole transaction it would
                // quietly take credit for the next write's collision too.
                //
                // Nested, so the violation rolls back to a savepoint. Without
                // one a failed statement aborts the surrounding transaction in
                // Postgres, and the audit and outbox writes below would fail
                // with "current transaction is aborted" — a narrower catch
                // that breaks what it was narrowed to protect.
                $this->database->connection()->transaction(fn () => $this->table('disputes')->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'payment_id' => $paymentId,
                    'gateway_reference' => $gatewayReference,
                    'state' => $state->value,
                    'reason' => $reason?->value,
                    'amount_minor' => $amount->amountMinor,
                    'currency' => $amount->currency->code,
                    // When this system recorded it, which is what a support
                    // screen wants.
                    'opened_at' => $now,
                    // And when the provider took the money, separately: that
                    // is the clock the reconciliation windows on, and the gap
                    // between the two is a queue, a retry and possibly a
                    // replay days later. Only when we were told — a movement
                    // on the wrong day is worse than no movement yet.
                    'provider_opened_at' => $openedAt,
                    'respond_by' => $respondBy,
                    // A dispute can arrive already decided: webhooks come out of
                    // order, and a `closed` event may be the first we hear of it
                    // (specifikáció 12.5). Recording it as unresolved would leave a
                    // finished dispute looking open for ever.
                    // A dispute can arrive already decided: webhooks come out of
                    // order, and a `closed` event may be the first we hear of it
                    // (specifikáció 12.5). Recording it as unresolved would leave a
                    // finished dispute looking open for ever.
                    'resolved_at' => $state->isResolved() ? $now : null,
                    // And the provider's own moment, separately, because the
                    // reconciliation windows on its clock. Only when we were
                    // told: derived from the opening it would put a dispute won
                    // weeks later back on the day it left.
                    'provider_resolved_at' => $state->isResolved() ? $resolvedAt : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            } catch (UniqueConstraintViolationException) {
                // Two webhooks for the same dispute arrived together. Theirs
                // is the row that exists; raising here would make one of a
                // pair of ordinary deliveries into a permanently failing job.
                $claimed = false;

                return;
            }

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
                    'reason' => $reason?->value,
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
                // Said out loud rather than left for the ledger to discover: more
                // is now on its way back than was ever taken, which means a refund
                // and a chargeback have crossed. Somebody has to look.
                'exceeds_payment' => $exceedsPayment,
            ]));

            // Claimed like every other provider reference we create a row
            // for. One provider account serves every tenant, so the provider's
            // own ledger is the whole platform's — and without this the
            // reconciliation cannot tell whose a `dp_…` movement is.
            $this->owners->claim($gatewayReference, GatewayObjectKind::Dispute, $this->syncProvider ?? $this->providers->ofReference($gatewayReference));

            if ($exceedsPayment) {
                $this->outbox->record(new OutboxEvent('dispute.exceeds_payment', [
                    'dispute_id' => $id,
                    'payment_id' => $paymentId,
                    'customer_id' => $payment->customerId,
                    'payment_minor' => $payment->amount->amountMinor,
                    'already_going_back_minor' => $alreadyGone->amountMinor,
                    'dispute_minor' => $amount->amountMinor,
                    'currency' => $amount->currency->code,
                ]));
            }

            if ($state->isResolved()) {
                // And the consequence, which is the whole point of hearing about
                // it. A dispute first seen as `lost` still costs the money, the
                // fee and the entitlement — announcing only that it opened leaves
                // the customer keeping what they charged back.
                $this->announceResolution($id, $payment, $state, $amount);
            }

        });

        if ($claimed === false) {
            $winner = $this->table('disputes')->where('gateway_reference', $gatewayReference)->first();

            if ($winner === null) {
                throw new RuntimeException(
                    "Dispute {$gatewayReference} collided with one that is no longer there."
                );
            }

            return $this->disputeFrom($winner);
        }

        return $this->disputeFrom($this->table('disputes')->where('id', $id)->first());
    }

    /**
     * The chargeback fee, once the provider's answer carries one
     * (HUMAN-QUEUE #96 c).
     *
     * `recordOnce`: `syncDispute()` re-asks the provider on every delivery of
     * every event on this dispute, so the same fee would otherwise be
     * reported as many times as the dispute has webhooks.
     *
     * NOT HANDLED (PR #91 review S6 c, deliberately, pending a HUMAN-QUEUE
     * item the owner is adding): some networks refund the chargeback fee
     * when the merchant WINS a dispute, and Stripe would report that as its
     * own later balance_transaction — a positive `fee` entry, or the
     * withdrawal's `fee` simply not appearing again. Nothing here reverses
     * an already-booked `dispute.fee_charged`. A won dispute's fee, once
     * booked, stays booked until that item is decided; this class does not
     * guess at the reversing entry's shape on its own.
     */
    private function recordDisputeFee(string $disputeId, ?Money $fee, ?Carbon $occurredAt = null): void
    {
        if ($fee === null) {
            return;
        }

        $this->outbox->recordOnce(
            new OutboxEvent(
                FeeEvent::DISPUTE_FEE_CHARGED,
                array_filter([
                    'dispute_id' => $disputeId,
                    'fee_minor' => $fee->amountMinor,
                    'currency' => $fee->currency->code,
                    // PR #91 review (S6 a): the earliest withdrawal's own
                    // moment — the same one `provider_opened_at` is dated
                    // from — not the moment the relay happens to publish the
                    // event. Matches `psp_fee.observed`'s own `occurred_at`.
                    'occurred_at' => $occurredAt?->toIso8601String(),
                ], static fn (mixed $value): bool => $value !== null),
                // Deterministic (HUMAN-QUEUE #96 c, PR #91 B3): `recordOnce`'s
                // own dedupe key only protects while THIS outbox row is still
                // there. A dispute is re-synced on every one of its webhooks,
                // long after `ventpay.retention.outbox_days` has pruned the
                // first one — a deterministic id is what stops the LEDGER
                // from booking the fee a second time once that happens.
                id: FeeEvent::idFor(FeeEvent::DISPUTE_FEE_CHARGED, $this->tenants->id(), $disputeId),
            ),
            'dispute.fee_charged:'.$disputeId,
        );
    }

    public function advanceDispute(string $disputeId, DisputeState $to, ?Carbon $resolvedAt = null): DisputeRef
    {
        $row = $this->table('disputes')->where('id', $disputeId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No dispute {$disputeId} in this tenant.");
        }

        $from = DisputeState::from((string) $row->state);

        if ($from === $to) {
            // The same state reported twice. Webhooks repeat; this is not an
            // error and raising here would make a duplicate notification into
            // a job that retries for ever.
            return $this->disputeFrom($row);
        }

        if (! in_array($to, $from->next(), true)) {
            if ($from->isResolved()) {
                // Out of order, which specifikáció 12.5 says to expect: an
                // older state arriving after the resolution. The newer state
                // wins and the older one is dropped — not raised, because a
                // webhook processor that throws here turns a normal
                // out-of-order delivery into a permanently failing job.
                return $this->disputeFrom($row);
            }

            throw ForbiddenDisputeTransition::between($from, $to);
        }

        $now = Date::now();

        $moved = 0;

        $this->database->connection()->transaction(function () use (
            $disputeId, $from, $to, $row, $resolvedAt, $now, &$moved
        ): void {
            $moved = $this->table('disputes')
                ->where('id', $disputeId)
                // Conditional on the state we decided from: two webhooks for
                // the same dispute arrive out of order more often than in
                // order.
                ->where('state', $from->value)
                ->update([
                    'state' => $to->value,
                    'resolved_at' => $to->isResolved() ? $now : null,
                    'provider_resolved_at' => $to->isResolved() ? $resolvedAt : null,
                    'updated_at' => $now,
                ]);

            if ($moved === 0) {
                return;
            }

            $this->audit->record(
                action: 'dispute.'.$to->value,
                resourceType: 'dispute',
                resourceId: $disputeId,
                actor: AuditActor::system(),
                changes: ['from' => $from->value, 'to' => $to->value],
            );

            // In the same transaction as the state it describes. Written
            // afterwards and failing, the early returns above make every retry
            // silent: the dispute is resolved, no event ever goes out, the
            // ledger does not reverse and the entitlement is not revoked.
            $this->announceResolution($disputeId, $this->find((string) $row->payment_id), $to, Money::of(
                (int) $row->amount_minor,
                $this->currencies->get((string) $row->currency),
            ));
        });

        if ($moved === 0) {
            // Somebody else moved it first — and what they moved it to is not
            // necessarily newer than what we were about to write.
            // `needs_response` can go to `under_review` *or* to `lost`, so a
            // loser that simply returns drops a lost dispute on the floor: no
            // ledger reversal, no entitlement decision, and the card network
            // has the money. That is worse than the exception it replaced,
            // which at least made the job retry.
            //
            // Re-decide from what is actually there. The `$from === $to` and
            // resolved-state arms above answer the cases where there really is
            // nothing left to do. With the provider's moment kept: dropping it
            // here left a won dispute whose return no reconciliation finds.
            return $this->advanceDispute($disputeId, $to, $resolvedAt);
        }

        return $this->disputeFrom($this->table('disputes')->where('id', $disputeId)->first());
    }

    /**
     * Says what a resolved dispute costs.
     *
     * Specifikáció 12.6. Three consequences, and this module ANNOUNCES all
     * three — it carries out none of them. The ledger reverses the revenue
     * and books the fee from this same event; the Dunning module's own
     * listener (HUMAN-QUEUE #96 b, PR #102 review, design SHOULD accepted
     * 2026-10-02) moves the subscription to `unpaid` and, through it, the
     * customer's entitlement to `read_only`. The default stated on the event
     * is immediate revocation, and the event says so rather than leaving a
     * consumer to infer it from an absence.
     *
     * Payments acts on nothing it announces here — not even its own
     * `entitlement_decision`. Reacting from inside this method would put
     * another module's failure mode inside THIS transaction: a subscription
     * that cannot legally reach `unpaid` yet (an expired trial the sweep has
     * not swept) would roll back the dispute's own resolved state, its audit
     * row and this very event along with it — the ledger reversal and the
     * chargeback fee lost over a problem that belongs to a different module
     * entirely. `DunningServiceProvider::followPayments()` states the same
     * principle for `payment.failed`/`payment.succeeded`: a listener, never
     * a call from here.
     */
    private function announceResolution(
        string $disputeId,
        PaymentRef $payment,
        DisputeState $state,
        Money $amount,
    ): void {
        if ($state === DisputeState::Lost) {
            // Specifikáció 12.6, owner decision HUMAN-QUEUE #96 (b),
            // 2026-10-01: a lost dispute is no longer only a recommendation —
            // ventPay itself acts on it. But NOT from here, and NOT inside
            // this transaction (PR #102 review, design SHOULD accepted
            // 2026-10-02): this module announces the fact, and that is ALL
            // it does. A listener on this very event, in the Dunning module
            // — which already owns the `past_due → unpaid` ladder — moves
            // the subscription and, through it, the entitlement, decoupled
            // from whatever this transaction commits.
            //
            // The reason is the same one `DunningServiceProvider.php`
            // already states for `followPayments()`: Payments has no business
            // knowing that anybody reacts to a lost dispute, and a failure in
            // that reaction must never roll back the ledger reversal, the fee
            // or this very event — an expired trial the sweep has not yet
            // swept, for one, is a deterministic `ForbiddenTransition` the
            // SUBSCRIPTION side has to absorb, not a reason to lose the
            // chargeback booking.
            $this->outbox->record(new OutboxEvent('dispute.lost', [
                'dispute_id' => $disputeId,
                'payment_id' => $payment->id,
                'customer_id' => $payment->customerId,
                'billing_document_id' => $payment->billingDocumentId,
                'amount_minor' => $amount->amountMinor,
                'currency' => $amount->currency->code,
                'entitlement_decision' => 'revoke',
            ]));
        }

        if ($state === DisputeState::Won) {
            $this->outbox->record(new OutboxEvent('dispute.won', [
                'dispute_id' => $disputeId,
                'payment_id' => $payment->id,
                'customer_id' => $payment->customerId,
                'amount_minor' => $amount->amountMinor,
                'currency' => $amount->currency->code,
                // An inquiry closed without a chargeback ends `won` too, and
                // no money ever left (PR #83 review): without this a consumer
                // reads it as a chargeback won back. Additive to /v1.
                'funds_withdrawn' => $this->table('disputes')->where('id', $disputeId)->whereNotNull('provider_opened_at')->exists(),
            ]));
        }
    }

    private function disputeFrom(object $row): DisputeRef
    {
        return $this->rows->disputeFrom($row);
    }

    public function syncFromProvider(string $gatewayReference, GatewayObjectKind $kind, ?string $provider = null): void
    {
        // The provider whose event this is answers for its own objects — a
        // dispute's first word names an object nobody claimed yet.
        $previous = $this->syncProvider;
        $this->syncProvider = $provider;

        try {
            $this->syncKind($gatewayReference, $kind);
        } finally {
            $this->syncProvider = $previous;
        }
    }

    private function syncKind(string $gatewayReference, GatewayObjectKind $kind): void
    {
        match ($kind) {
            GatewayObjectKind::PaymentIntent => $this->syncPayment($gatewayReference),
            GatewayObjectKind::Refund => $this->syncRefund($gatewayReference),
            GatewayObjectKind::Dispute => $this->syncDispute($gatewayReference),
            // A checkout's objects are `Checkouts`' to sync; a customer is
            // never synced at all — it is claimed only to find a tenant; a
            // connected account is `Merchants`' (Connect V3b).
            GatewayObjectKind::CheckoutSession, GatewayObjectKind::SetupIntent, GatewayObjectKind::Customer,
            GatewayObjectKind::ConnectedAccount => throw new InvalidArgumentException(
                "A {$kind->value} is not a payment's object."
            ),
        };
    }

    /**
     * What the provider says the intent is now, applied to our payment.
     *
     * This is also the resolution HUMAN-QUEUE #24 was raised for: a payment
     * left `unknown` because the provider came apart mid-answer is decided
     * here, by asking rather than by assuming.
     *
     * Resolved through the *attempt*, not through the payment. A retry gives
     * the payment a new intent and overwrites `payments.gateway_reference`
     * with it; the old intent then names an attempt and nothing else. Looked
     * up the other way, every late event about a superseded intent became a
     * dead letter — and the one case that matters, an abandoned intent the
     * customer went back and completed, would have been a customer charged
     * twice with nothing but a log line about an unknown object.
     */
    private function syncPayment(string $gatewayReference): void
    {
        $attempt = $this->table('payment_attempts')
            ->where('gateway_reference', $gatewayReference)
            // Ordered, because first() without one lets the database choose.
            // Two attempts cannot share a reference today — every attempt()
            // opens its own intent — but "cannot happen" decided silently is
            // the shape of a later bug, and the ordinal is what says which
            // came first.
            ->orderBy('ordinal')
            ->first();

        if ($attempt === null) {
            throw UnknownGatewayObject::reference($gatewayReference);
        }

        $payment = $this->find((string) $attempt->payment_id);

        // Our own figure goes with the question, so the adapter can refuse an
        // answer about a different amount. Reading the response's amount and
        // believing it is how a payment for 31 000 Ft gets recorded as
        // 310,00 EUR.
        $observed = $this->gatewayFor($gatewayReference)->findPaymentIntent($gatewayReference, $payment->amount);

        if ($observed === null) {
            // We could not ask. Not an outcome — the caller retries, and an
            // event that never gets an answer becomes a dead letter somebody
            // looks at.
            throw GatewayCallFailed::unanswered("what became of {$gatewayReference}");
        }

        if ($this->stateFrom($observed->status)->isSettled() && $observed->settledAt === null) {
            // Said out loud, and only here. On the synchronous path our clock
            // and the provider's differ by a round trip; on this one — a
            // webhook, a queue, possibly a replay days later — they differ by
            // however long that took, and a month's settlements dated by the
            // wrong one is a month that will not close.
            Log::warning('The provider did not say when a payment settled; using our own clock.', [
                'payment_id' => $payment->id,
                'gateway_reference' => $gatewayReference,
            ]);
        }

        $offSession = (bool) $attempt->off_session;

        // The intent the payment is currently pointed at. settle() restates
        // that pointer, so it may only run for this one — or for an older one
        // that turns out to be where the money actually is.
        if ($payment->gatewayReference === $gatewayReference) {
            // settle() holds the state machine, which is what keeps an event
            // that arrives out of order from moving a payment backwards: there
            // is no arrow out of succeeded, and a stale notification cannot
            // make one.
            $this->settle($payment->id, (string) $attempt->id, $observed, $offSession);

            return;
        }

        $this->syncSupersededAttempt($payment, $attempt, $observed, $offSession);
    }

    /**
     * What the provider says a dispute is now, applied (HUMAN-QUEUE #28).
     *
     * The processor found the tenant — through the dispute's own reference,
     * or on its first word through the disputed payment's. What the dispute
     * IS comes from here: the provider is asked, and its answer has to name a
     * payment of THIS tenant, or nothing is written. The routing hint picked
     * the tenant; it does not get to pick the payment.
     *
     * The dates are the provider's money movements (HUMAN-QUEUE #35): taken
     * on one day, given back — if won — on another, each where the
     * reconciliation will look for it.
     */
    private function syncDispute(string $gatewayReference): void
    {
        $gateway = $this->gatewayFor($gatewayReference);
        $gateway->capabilities()->require('disputes');

        $found = $gateway->findDispute($gatewayReference);

        if ($found === null) {
            // Could not ask, or could not read the answer. Thrown so the
            // queue asks again, rather than recording nothing as if it were
            // an answer.
            throw new RuntimeException("The provider could not say what dispute {$gatewayReference} is.");
        }

        $attempt = $this->table('payment_attempts')
            ->where('gateway_reference', $found->paymentReference)
            ->orderBy('ordinal')
            ->first();
        $paymentId = $attempt === null
            ? $this->table('payments')->where('gateway_reference', $found->paymentReference)->value('id')
            : $attempt->payment_id;

        if ($paymentId === null) {
            // The dispute disputes a payment this tenant does not have. Either
            // the hint routed it wrong or the payment is not ours at all; in
            // both cases writing it here would be somebody else's chargeback
            // on our books.
            throw UnknownGatewayObject::reference($found->paymentReference);
        }

        $row = $this->table('disputes')->where('gateway_reference', $gatewayReference)->first();

        if ($row === null) {
            // A racing worker may open it first with an OLDER answer; its
            // row is then returned here unchanged, so this one carries on
            // below with its own answer rather than stopping (PR #83 review).
            $this->openDispute(
                (string) $paymentId,
                $gatewayReference,
                $found->state,
                $found->amount,
                $found->reason,
                $found->respondBy,
                $found->withdrawnAt,
                $found->state === DisputeState::Won ? $found->reinstatedAt : null,
            );

            $row = $this->table('disputes')->where('gateway_reference', $gatewayReference)->first();

            if ($row === null) {
                throw new RuntimeException("Dispute {$gatewayReference} was opened and cannot be read back.");
            }
        }

        $dispute = $this->disputeFrom($row);

        // HUMAN-QUEUE #96 (c): independent of the state walk below — the fee
        // is a fact about money already withdrawn, not about which state the
        // dispute is currently recorded in.
        $this->recordDisputeFee($dispute->id, $found->fee, $found->withdrawnAt);

        $withdrawnAt = $found->withdrawnAt;

        if ($row->provider_opened_at === null && $withdrawnAt !== null) {
            // An inquiry that became a chargeback: the money left after we
            // first heard of it, and that is the day the movement belongs to.
            $this->database->connection()->transaction(function () use ($dispute, $withdrawnAt): void {
                $updated = $this->table('disputes')
                    ->where('id', $dispute->id)
                    ->whereNull('provider_opened_at')
                    ->update(['provider_opened_at' => $withdrawnAt, 'updated_at' => Date::now()]);

                if ($updated > 0) {
                    $this->audit->record(
                        action: 'dispute.funds_withdrawn',
                        resourceType: 'dispute',
                        resourceId: $dispute->id,
                        actor: AuditActor::system(),
                        changes: ['provider_opened_at' => $withdrawnAt->toIso8601String()],
                    );
                }
            });
        }

        // The provider may skip a step we model — an inquiry straight to
        // review — so the dispute walks through what lies between. Three
        // rules, and each one closed a way to write what the provider never
        // said (PR #83 review):
        //
        // - an answer BEHIND ours is an older version of the object — two
        //   workers on one dispute, the slower one reading first — and
        //   writes nothing (payments.md: an older version never overwrites
        //   a newer one);
        // - a step on the way is only ever an OPEN state, and only one the
        //   answer lies beyond;
        // - won or lost is written when the provider says exactly that. A
        //   fabricated `won` would swallow the real `lost` that follows,
        //   because resolved is resolved.
        $from = DisputeState::from((string) $row->state);

        if ($from !== $found->state && ! $from->isResolved()) {
            if (self::disputeRank($found->state) <= self::disputeRank($from)) {
                // Silent would make the day the provider really steps back
                // invisible; a line is enough to notice it.
                Log::info('A dispute answer was behind the recorded state; nothing written.', [
                    'gateway_reference' => $gatewayReference,
                    'recorded' => $from->value,
                    'answered' => $found->state->value,
                ]);

                return;
            }

            while ($from !== $found->state) {
                if (in_array($found->state, $from->next(), true)) {
                    $next = $found->state;
                } else {
                    $between = array_values(array_filter(
                        $from->next(),
                        fn (DisputeState $state): bool => ! $state->isResolved()
                            && self::disputeRank($state) < self::disputeRank($found->state),
                    ));

                    if ($between === []) {
                        throw ForbiddenDisputeTransition::between($from, $found->state);
                    }

                    $next = $between[0];
                }

                $this->advanceDispute(
                    $dispute->id,
                    $next,
                    $next === DisputeState::Won ? $found->reinstatedAt : null,
                );

                $from = $next;
            }
        }

        $reinstatedAt = $found->reinstatedAt;

        if ($from === DisputeState::Won && $reinstatedAt !== null && $row->provider_resolved_at === null) {
            // Won before the provider's return showed: the date arrives with a
            // later event (`funds_reinstated`), and without this the return
            // would never enter the reconciliation (#35).
            $this->database->connection()->transaction(function () use ($dispute, $reinstatedAt): void {
                $updated = $this->table('disputes')
                    ->where('id', $dispute->id)
                    ->where('state', DisputeState::Won->value)
                    ->whereNull('provider_resolved_at')
                    ->update(['provider_resolved_at' => $reinstatedAt, 'updated_at' => Date::now()]);

                if ($updated > 0) {
                    $this->audit->record(
                        action: 'dispute.funds_reinstated',
                        resourceType: 'dispute',
                        resourceId: $dispute->id,
                        actor: AuditActor::system(),
                        changes: ['provider_resolved_at' => $reinstatedAt->toIso8601String()],
                    );
                }
            });
        }
    }

    /**
     * How far along its life a dispute is: an inquiry, a chargeback waiting
     * for our answer, one under the network's review, and decided.
     */
    private static function disputeRank(DisputeState $state): int
    {
        return match ($state) {
            DisputeState::WarningNeedsResponse => 0,
            DisputeState::NeedsResponse => 1,
            DisputeState::UnderReview => 2,
            DisputeState::Won, DisputeState::Lost => 3,
        };
    }

    private function syncRefund(string $gatewayReference): void
    {
        $row = $this->table('refunds')->where('gateway_reference', $gatewayReference)->first();

        if ($row === null) {
            throw UnknownGatewayObject::reference($gatewayReference);
        }

        $refund = $this->refundFrom($row);

        // The same question the refund path already asks after a timeout,
        // asked because the provider said something changed. It moves the
        // refund only on evidence, which is what closes out the `processing`
        // refunds M2.2 had no way to resolve.
        $this->askAgain($refund, $refund->paymentId);
    }

    /**
     * An event about an intent the payment has moved on from.
     *
     * Three outcomes, and the difference between them is money:
     *
     * - it did not settle — the attempt row learns its final state and the
     *   payment is left alone; the current intent is what the payment is;
     * - it settled and the payment is still open — then *this* is where the
     *   money is, however old the intent, and the payment settles against it;
     * - it settled and the payment is closed — the money arrived for an
     *   invoice that is already paid, or for one this payment gave up on.
     *   Recorded loudly and not written over.
     *
     * The cut for the last two is `isFinal()`, not `isSettled()`. A `failed`
     * or `canceled` payment is not settled, and the state machine has no arrow
     * out of either — so reading "not settled" as "still open" sent a
     * superseded intent's settlement into settle(), which threw
     * ForbiddenPaymentTransition. The path is reachable on today's code: a
     * refused card, a retry, the retry fails for good, and the customer then
     * finishes the first intent on a tab nobody closed. The money is in the
     * bank, the payment says failed, the invoice is open, and dunning charges
     * again — with the only trace a transition error in the dead letter,
     * instead of the alarm built for exactly this.
     */
    private function syncSupersededAttempt(
        PaymentRef $payment,
        object $attempt,
        PaymentIntentResult $observed,
        bool $offSession,
    ): void {
        $state = $this->stateFrom($observed->status);

        if (! $state->isSettled()) {
            $this->recordAttemptState($attempt, $state, $observed);

            return;
        }

        if (! $payment->state->isFinal()) {
            $this->settle($payment->id, (string) $attempt->id, $observed, $offSession);

            return;
        }

        $this->recordMoneyAfterClose($payment, $attempt, $observed, $state);
    }

    /**
     * A superseded attempt's own outcome, written down and audited.
     *
     * Audited because it is a domain write, and the platform rule does not
     * carve out the small ones: this row is what a chargeback defence reads to
     * show which card was tried when, and a change to it with no trail is a
     * change nobody can account for.
     */
    private function recordAttemptState(object $attempt, PaymentState $state, PaymentIntentResult $observed): void
    {
        $this->database->connection()->transaction(function () use ($attempt, $state, $observed): void {
            $this->table('payment_attempts')->where('id', $attempt->id)->update([
                'state' => $state->value,
                'failure_code' => $observed->failureCode,
                'updated_at' => Date::now(),
            ]);

            $this->audit->record(
                action: 'payment.attempt_'.$state->value,
                resourceType: 'payment',
                resourceId: (string) $attempt->payment_id,
                actor: $this->actors->actor(),
                changes: [
                    'attempt_id' => (string) $attempt->id,
                    'state' => $state->value,
                    'failure_code' => $observed->failureCode,
                    'learned_from' => 'a provider notification about a superseded intent',
                ],
            );
        });
    }

    /**
     * Money that arrived for a payment that is already over.
     *
     * Two shapes, one record: the invoice was collected on another intent and
     * the customer has now paid twice, or this payment failed and gave up
     * while an abandoned intent went through anyway. Both leave money in the
     * bank that the payment does not account for, both need a human, and
     * neither may be repaired automatically — which of two charges to give
     * back, or whether to reopen an invoice somebody wrote off, is a decision
     * with a customer at the other end of it.
     */
    private function recordMoneyAfterClose(
        PaymentRef $payment,
        object $attempt,
        PaymentIntentResult $observed,
        PaymentState $state,
    ): void {
        $this->database->connection()->transaction(function () use ($payment, $attempt, $observed, $state): void {
            $this->recordAttemptState($attempt, $state, $observed);

            $changes = [
                'attempt_id' => (string) $attempt->id,
                'payment_state' => $payment->state->value,
                // Named for what it is rather than for the happy case: on a
                // failed payment there is no settled reference, and calling it
                // one would describe the wrong situation to whoever reads this
                // row a year from now.
                'payment_reference' => $payment->gatewayReference,
                'settled_reference' => $observed->reference,
                'amount_minor' => $observed->amount->amountMinor,
                'currency' => $observed->amount->currency->code,
            ];

            $this->audit->record(
                action: 'payment.money_after_close',
                resourceType: 'payment',
                resourceId: $payment->id,
                actor: $this->actors->actor(),
                changes: $changes,
            );

            // Once per attempt: the same event redelivered must not raise the
            // alarm again, or whoever reads it cannot tell one stray charge
            // from four notifications about one.
            $this->outbox->recordOnce(
                new OutboxEvent('payment.money_after_close', [
                    'payment_id' => $payment->id,
                    'attempt_id' => (string) $attempt->id,
                    'payment_state' => $payment->state->value,
                    'billing_document_id' => $payment->billingDocumentId,
                    'customer_id' => $payment->customerId,
                    'amount_minor' => $observed->amount->amountMinor,
                    'currency' => $observed->amount->currency->code,
                ]),
                'payment.money_after_close:'.$attempt->id,
            );
        });

        // The alarm itself is the outbox event: `payment.money_after_close` is
        // on ventpay.outbox.alarms, so recording it also reaches the log. Not
        // repeated here — before the isFinal() fix this case was loud by
        // accident (a transition error in a dead letter), and making it quiet
        // would have been the trade HUMAN-QUEUE #26 forbids.
    }

    public function find(string $paymentId): PaymentRef
    {
        $row = $this->table('payments')->where('id', $paymentId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No payment {$paymentId} in this tenant.");
        }

        return $this->paymentFrom($row);
    }

    public function latestOffSessionFor(string $billingDocumentId, Carbon $since): ?PaymentRef
    {
        // By the ATTEMPT, not the payment row: a declined payment is retried
        // on the same row (a new ordinal), so a question asked an hour ago
        // can sit on a row opened days ago. Off-session attempts only.
        $row = $this->table('payments')
            ->join('payment_attempts', 'payment_attempts.payment_id', '=', 'payments.id')
            ->where('payments.billing_document_id', $billingDocumentId)
            ->where('payment_attempts.off_session', true)
            ->where('payment_attempts.attempted_at', '>=', $since)
            ->orderByDesc('payment_attempts.attempted_at')
            ->orderByDesc('payment_attempts.ordinal')
            ->orderByDesc('payment_attempts.id')
            ->select('payments.*')
            ->first();

        return $row === null ? null : $this->paymentFrom($row);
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

        $document = $this->documents->find($billingDocumentId);

        $existing = $this->table('payments')
            ->where('billing_document_id', $billingDocumentId)
            ->whereNotIn('state', [PaymentState::Failed->value, PaymentState::Canceled->value])
            ->first();

        if ($existing !== null) {
            // A live payment already covers this document. Returning it rather
            // than opening a second one is the whole of "started twice, charged
            // once" — and the partial unique index behind it is what survives
            // two workers racing.
            $payment = $this->paymentFrom($existing);

            if ($payment->state->isSettled() && $document->status !== DocumentStatus::Paid) {
                // Settled here, unpaid there: the settlement was interrupted
                // between the two writes. Finishing it now is the only way out
                // — without this the money stays ours, the document stays open
                // for ever, and every later call returns this same row without
                // trying again.
                $this->recordSettlement($payment);

                return $payment;
            }

            if (! $payment->state->isSettled() && $payment->amount->isGreaterThan($document->outstanding())) {
                // A CREDIT NOTE LANDED WHILE THIS PAYMENT WAS IN FLIGHT. The
                // collection below already charges what is outstanding, but
                // this branch returns earlier — so a payment still waiting on
                // strong authentication would have been handed back at its
                // original figure, the customer would have completed it, and
                // they would have paid the full invoice while holding a credit
                // note for part of it.
                //
                // Not silently reduced: the instruction is already at the
                // provider, and an amount cannot be lowered from here. Not
                // silently allowed either. Whoever issued the credit note has
                // to cancel this payment first, and the alarm is how they find
                // out — the same shape as every other "the two sides disagree
                // and a person must look" event in this module.
                // ONCE, keyed on the payment. The dunning ladder reaches this
                // on every pass until somebody resolves it, and twelve
                // identical rows on a list whose whole purpose is that a
                // person reads it are not an alarm, they are noise.
                $this->outbox->recordOnce(
                    new OutboxEvent('payment.exceeds_outstanding', [
                        'payment_id' => $payment->id,
                        'billing_document_id' => $billingDocumentId,
                        'customer_id' => $document->customerId,
                        'amount_minor' => $payment->amount->amountMinor,
                        'outstanding_minor' => $document->outstanding()->amountMinor,
                        'currency' => $payment->amount->currency->code,
                    ]),
                    'payment.exceeds_outstanding:'.$payment->id,
                );

                throw PaymentExceedsOutstanding::of(
                    $payment->id,
                    $billingDocumentId,
                    $payment->amount,
                    $document->outstanding(),
                );
            }

            $failure = $payment->failureCode === null ? null : GatewayFailure::tryFrom($payment->failureCode);

            if ($offSession
                && $payment->state === PaymentState::RequiresPaymentMethod
                // Merchant-initiated from the start: a customer's own portal
                // payment has no mandate, and retried here it would go out
                // as a customer-initiated charge with nobody present.
                && $payment->mandateId !== null
                // Only for a decline worth asking again. `authentication_required`
                // waits on the customer, and an unusable card stays unusable
                // — asked again silently, both break the payments rules.
                && $failure?->isRetryable() === true
                // Only while something is owed: a void or paid document is
                // not, whatever payment is still open against it.
                && $document->status === DocumentStatus::Open) {
                // DECLINED, and waiting for another try. Stripe leaves a
                // refused intent in this state rather than failing it, so it
                // is live — and handed back as it was, the next dunning rung
                // "failed" on the old answer without the card being asked, and
                // one decline spent the whole schedule. A merchant-initiated
                // charge on it is a NEW attempt, through the same door a
                // customer uses with another card: a new ordinal, a new key,
                // one payment with its history.
                //
                // Only off-session. `requires_action` and the in-doubt states
                // are NOT retried: the first waits on the customer, and the
                // others may already have the money moving. retryWith() takes
                // the payment out of `requires_payment_method` BEFORE the
                // provider call, so a retry interrupted after the provider
                // answered is in doubt, not declined, and is not retried again.
                return $this->retryWith($payment->id, $paymentMethodId);
            }

            if ($offSession
                && $payment->state === PaymentState::RequiresPaymentMethod
                && $payment->mandateId === null
                // The same card refused for a reason that does not pass — an
                // unusable card, a blocked issuer — is not asked again
                // silently, portal or not (the payments rules).
                && ($payment->paymentMethodId !== $paymentMethodId || $failure?->isRetryable() === true)
                && $document->status === DocumentStatus::Open) {
                // A CUSTOMER'S OWN portal payment, declined and waiting for
                // another card. It cannot be retried merchant-initiated — it
                // has no mandate — and handed back as it was, the dunning rung
                // "failed" on it without any card being asked, rung after
                // rung. It is cancelled (at the provider too, so the abandoned
                // page cannot confirm it later) and a real off-session payment
                // is opened in its place, below.
                //
                // Refused BEFORE the customer's own payment is cancelled at the
                // provider: on a switched-off account nothing would replace it.
                $this->assertTakesNewCharges($this->providerOfMethod($paymentMethodId));

                $superseded = $this->cancel($payment->id, 'superseded by a merchant-initiated charge');

                if ($superseded->state->isSettled()) {
                    // The customer finished it meanwhile: that is the payment.
                    return $superseded;
                }
            } else {
                return $payment;
            }
        }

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

        // After the healing branch above, before any new intent: a switched-
        // off account finishes what is in flight and starts nothing new.
        $this->assertTakesNewCharges($this->providerOfMethod($paymentMethodId));

        // WHAT IS STILL OWED, not the frozen total. The freeze exists so that
        // what is collected is what was issued — but a credit note issued
        // since is also something that was issued, and it says part of that
        // claim is gone. Charging the original figure takes money from a
        // customer holding a credit note for it.
        //
        // Still not recomputed here: `outstanding()` is the document's own
        // arithmetic on its own frozen columns, and Billing owns both.
        $amount = $document->outstanding();

        if (! $amount->isPositive()) {
            // Credited in full. Nothing is owed, and a zero or negative
            // collection would reach the gateway as a charge for nothing.
            // "Nothing outstanding", not "credited in full". Both a fully
            // credited document and one whose total is zero — a hundred per
            // cent coupon — arrive here, and telling the second one it was
            // corrected is a message about something that never happened.
            throw new InvalidArgumentException(
                "Nothing is outstanding on billing document {$billingDocumentId}; there is nothing to collect."
            );
        }

        $paymentId = (string) Str::uuid();
        $now = Date::now();

        try {
            // Through a transaction so the violation rolls back to a savepoint
            // rather than poisoning whatever transaction we are inside. In
            // Postgres a failed statement aborts the whole transaction, and
            // the very next query — the one that fetches the winner — would
            // fail with "current transaction is aborted" instead.
            $this->database->connection()->transaction(fn () => $this->insertPayment(
                $paymentId, $billingDocumentId, $document->customerId, $paymentMethodId, $mandate, $amount, $now
            ));
        } catch (UniqueConstraintViolationException) {
            // The partial index caught a second live payment for this
            // document — two workers reached here together. The loser wants
            // the winner's payment, not a 500 in a situation the system
            // handled correctly.
            $winner = $this->table('payments')
                ->where('billing_document_id', $billingDocumentId)
                ->whereNotIn('state', [PaymentState::Failed->value, PaymentState::Canceled->value])
                ->first();

            if ($winner === null) {
                throw new RuntimeException(
                    "Payment for document {$billingDocumentId} collided with one that is no longer there."
                );
            }

            return $this->paymentFrom($winner);
        }

        return $this->attempt($paymentId, $method, $mandate, $amount, $document->customerId, $offSession);
    }

    private function insertPayment(
        string $paymentId,
        string $billingDocumentId,
        string $customerId,
        string $paymentMethodId,
        ?MandateRef $mandate,
        Money $amount,
        Carbon $now,
    ): void {
        $this->table('payments')->insert([
            'id' => $paymentId,
            'tenant_id' => $this->tenants->id(),
            'billing_document_id' => $billingDocumentId,
            'customer_id' => $customerId,
            'payment_method_id' => $paymentMethodId,
            'mandate_id' => $mandate?->id,
            'state' => PaymentState::RequiresConfirmation->value,
            'amount_minor' => $amount->amountMinor,
            'currency' => $amount->currency->code,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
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
        string $customerId,
        bool $offSession,
    ): PaymentRef {
        // The provider's own customer, not ours (HUMAN-QUEUE #119): the card
        // hangs from it, and our id in its place is a refused charge. Before
        // the attempt row, so a refusal to find or make one writes nothing.
        // The gateway that holds this card (owner decision, 2026-11-01): a
        // tenant that moved gateways still renews the cards saved before the
        // move where they were saved.
        $provider = $this->cardProvider($method->provider);
        // The choke point: the account that would take the money must take
        // new money (HUMAN-QUEUE #71 b) — the card's gateway, not the active.
        $this->assertTakesNewCharges($provider);
        $gateway = $this->gatewayOf($provider);
        $customerReference = $this->gatewayCustomers->for($customerId, $gateway);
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
            ? $gateway->confirmOffSession(new OffSessionRequest(
                amount: $amount,
                customerReference: $customerReference,
                paymentMethodToken: $method->gatewayToken,
                // The provider's own reference when it has one, ours
                // otherwise: a mandate we recorded before the provider knew
                // about it still has to be quoted on the charge.
                mandateReference: (string) ($mandate->gatewayReference ?? $mandate->id),
                idempotencyKey: $key,
            ))
            : $gateway->createPaymentIntent(new PaymentIntentRequest(
                amount: $amount,
                customerReference: $customerReference,
                idempotencyKey: $key,
                paymentMethodToken: $method->gatewayToken,
            ));

        return $this->settle($paymentId, $attemptId, $result, $offSession, $provider);
    }

    private function settle(
        string $paymentId,
        string $attemptId,
        PaymentIntentResult $result,
        bool $offSession,
        ?string $provider = null,
    ): PaymentRef {
        $state = $this->stateFrom($result->status);
        // Who made the intent: the caller says when it knows (a new charge);
        // otherwise the register, which knows every intent we claimed.
        $provider ??= $this->providers->ofReference($result->reference);
        $now = Date::now();

        $this->database->connection()->transaction(function () use (
            $paymentId, $attemptId, $result, $state, $offSession, $now, $provider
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
                // The provider's clock, not ours. The reconciliation compares
                // a window of its ledger against our rows dated in the same
                // window, so a payment it timed at 23:58 and we wrote at 00:03
                // would be a missing event in one month and an unknown
                // transaction in the next — one correct payment, two open
                // items, both blocking a close that cannot be undone. Ours is
                // the fallback, used knowingly when it said nothing.
                'settled_at' => $state->isSettled() ? ($result->settledAt ?? $now) : null,
                'updated_at' => $now,
            ]);

            // Inside the same transaction as the reference it names. A webhook
            // about this intent can arrive before the commit, and an owners
            // row written afterwards would leave the processor unable to find
            // the tenant for a payment that already exists.
            $this->owners->claim($result->reference, GatewayObjectKind::PaymentIntent, $provider);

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
            // HUMAN-QUEUE #96 (c): `$result->fee` is only ever populated on
            // the query-back path (`findPaymentIntent`'s expanded balance
            // transaction) — never trusted from the webhook payload itself.
            $this->recordSettlement($payment, $result->fee);

            return $payment;
        }

        if ($state === PaymentState::RequiresAction) {
            // Specifikáció 12.3: never a silent retry. The event is what asks
            // the customer to come back and confirm, and without it an
            // off-session renewal simply stops with nobody told.
            // Once per attempt. Since M2.3 the same settle() can be reached
            // again by a webhook — the provider sends more than one event for
            // one intent — and an undeduplicated event means the customer is
            // asked to finish the same challenge three times.
            $this->outbox->recordOnce(
                new OutboxEvent('payment.requires_action', [
                    'payment_id' => $paymentId,
                    'billing_document_id' => $payment->billingDocumentId,
                    'customer_id' => $payment->customerId,
                    'off_session' => $offSession,
                    // Our own short-lived address, never the provider's (#25/#90 a):
                    // its query string is a capability, and this payload is kept
                    // for 30 days and delivered to the tenant's endpoints.
                    'action_url' => $result->requiresActionUrl === null
                        ? null
                        : $this->actionLinks->issue($paymentId, $result->requiresActionUrl),
                ]),
                // The URL is in the key, not only the attempt. A challenge
                // the customer never finished can be replaced by a new one on
                // the same intent, and sending them back to the old address is
                // sending them somewhere that may no longer work. Hashed, so
                // the dedupe key carries no capability of its own.
                'payment.requires_action:'.$attemptId.':'
                    .substr(hash('sha256', (string) $result->requiresActionUrl), 0, 16),
            );

            return $payment;
        }

        if ($state === PaymentState::Unknown) {
            // Neither `payment.failed` nor `payment.succeeded`: the first tells
            // dunning to try again — the double charge — and the second tells
            // the ledger money arrived. An event of its own, so somebody can
            // see which payments are in doubt and M2.3 can resolve them by
            // asking the provider.
            $this->outbox->recordOnce(
                new OutboxEvent('payment.outcome_unknown', [
                    'payment_id' => $paymentId,
                    'billing_document_id' => $payment->billingDocumentId,
                    'customer_id' => $payment->customerId,
                    'amount_minor' => $payment->amount->amountMinor,
                    'currency' => $payment->amount->currency->code,
                    'gateway_reference' => $payment->gatewayReference,
                ]),
                'payment.outcome_unknown:'.$attemptId,
            );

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

        // Once per attempt and state, not once per call. A provider sends
        // several events about one intent, and since M2.3 each of them reaches
        // here — announced every time, dunning starts a step and mails the
        // customer for every notification about the same refusal.
        //
        // The failure *code* is deliberately not in the key, but its
        // consequences are. What varies between the create response and a
        // later read of the same intent is how one refusal is worded
        // (`insufficient_funds` in the error body, `card_declined` on
        // `last_payment_error`), and wording is not a second fact.
        //
        // The customer can, though, confirm the same intent again with another
        // card from the browser — no new attempt row, same state, a genuinely
        // different refusal. What makes that worth announcing is not the new
        // word but the new consequence: whether dunning may retry, whether the
        // customer has to act, whether the card comes off file. Those three go
        // in the key, so a second refusal that changes nothing stays quiet and
        // one that changes what happens next gets through.
        $this->outbox->recordOnce(
            new OutboxEvent('payment.failed', [
                'payment_id' => $paymentId,
                'billing_document_id' => $payment->billingDocumentId,
                'customer_id' => $payment->customerId,
                'payment_state' => $state->value,
                'failure_code' => $result->failureCode,
                'retryable' => $failure?->isRetryable() ?? false,
                'needs_customer' => $failure?->needsCustomer() ?? false,
            ]),
            'payment.failed:'.$attemptId.':'.$state->value.':'
                .($failure?->isRetryable() ?? false ? 'r' : '-')
                .($failure?->needsCustomer() ?? false ? 'c' : '-')
                .($failure?->mustDetach() ?? false ? 'd' : '-'),
        );

        if ($failure?->mustDetach() ?? false) {
            // .claude/rules/payments.md: zero retries *and* the method off
            // file. Zero retries alone leaves the token there for the next
            // renewal to try, which is the same retry a month later.
            //
            // Not gated on the payment being terminal: a card refused as
            // stolen leaves the intent at `requires_payment_method`, which is
            // exactly the state where somebody would otherwise offer the same
            // card again.
            $this->detachAfterRefusal((string) $payment->paymentMethodId, $failure);
        }

        return $payment;
    }

    /**
     * Everything that follows the money arriving, in one transaction.
     *
     * The payment row, the document and the outbox event used to be three
     * separate writes. If the middle one failed — a document voided in the
     * meantime, a deadlock, a dropped connection — the payment said
     * `succeeded`, the document stayed `open`, and no event went out: the money
     * was ours, the invoice looked unpaid for ever, and dunning chased a
     * customer who had paid. The outbox pattern exists precisely so that the
     * event and the state it describes cannot come apart.
     *
     * Idempotent, because a settled payment reached twice — by the call that
     * made it and by a webhook — is the normal case: `markPaid` tolerates a
     * document that is already paid, and the event is only written once.
     */
    private function recordSettlement(PaymentRef $payment, ?Money $fee = null): void
    {
        // MONEY HAS ACTUALLY LANDED, which is the half of this that matters.
        // The refusal in `collect()` guards the branch where nothing happens —
        // an in-flight payment being handed back — and the second reviewer's
        // point is that the settlement path had no check at all: a customer
        // completing strong authentication pays the pre-credit figure, this
        // runs, and the ledger books the whole of it against a receivable a
        // credit note has already partly released. The claim goes negative and
        // nothing owes the customer the difference back.
        //
        // We cannot decide what to do about it: refund, or credit the next
        // invoice, is a conversation with a customer. What we can do is refuse
        // to let it pass unseen — the same answer this module already gives to
        // money arriving after a payment is closed.
        $this->database->connection()->transaction(function () use ($payment, $fee): void {
            // Read INSIDE the transaction, and only where the settlement
            // actually moves the document. Both halves were wrong at first:
            //
            // Outside, a credit note committing between the read and the write
            // left the overshoot unseen — narrow, but silent.
            //
            // And on every entry, the alarm fired on the ORDINARY case this
            // method exists to tolerate: a settled payment reaching here twice
            // — once from the call that made it, once from a replayed provider
            // notification — after a perfectly normal partial refund. Nothing
            // has arrived, the refund liability is already booked correctly,
            // and a list whose whole value is that a person reads it gets a
            // row for every customer who was ever part refunded. The second
            // reviewer reproduced that.
            //
            // A document already `paid` is that replay. The overshoot can only
            // happen where money is landing for the first time.
            $document = $this->documents->find($payment->billingDocumentId);

            if (in_array($document->status, [DocumentStatus::Void, DocumentStatus::Credited, DocumentStatus::Uncollectible], true)) {
                // Money on a document that no longer exists — a token order
                // voided while its charge was still waiting on the customer,
                // or any void that raced a settlement. Marking it paid is
                // refused (a void is terminal), and throwing here rolled the
                // whole settlement back: the money was in the bank with no
                // record and no alarm. A person decides what happens to it —
                // almost always a refund — so it is raised, not repaired.
                //
                // A document credited in full (HUMAN-QUEUE #65) is the same
                // case: nothing is owed, and the money is not a payment of
                // anything. So is a written-off one: the claim was given up,
                // and how money arriving on it is booked is an accountant's
                // decision (HUMAN-QUEUE #91), not this method's.

                $this->raiseMoneyAfterClose($payment, $document->status);

                return;
            }

            $arriving = $document->status !== DocumentStatus::Paid;

            // Through the contract, not into Billing's table: the document is
            // Billing's row, and reaching into it from here is a boundary
            // crossing no import check would notice.
            try {
                $locked = $this->documents->markPaid($payment->billingDocumentId, (string) $payment->gatewayReference);
            } catch (DocumentNoLongerPayable $closed) {
                // Read open above, closed by the time the lock was ours: a
                // void, a full credit note or a write-off committed in between. Without
                // this the refusal rolled the settlement back and the money
                // stayed in the bank with no record and no alarm.
                $this->raiseMoneyAfterClose($payment, $closed->status);

                return;
            }

            // AFTER the mark, on the figure read under its lock — not the
            // unlocked read above. A credit note committing in between would
            // otherwise leave an overshoot unseen, or be reported beside
            // `money_after_close` with an amount that was already stale.
            if ($arriving && $payment->amount->isGreaterThan($locked->outstanding())) {
                $this->outbox->recordOnce(
                    new OutboxEvent('payment.money_exceeds_outstanding', [
                        'payment_id' => $payment->id,
                        'billing_document_id' => $payment->billingDocumentId,
                        'customer_id' => $payment->customerId,
                        'amount_minor' => $payment->amount->amountMinor,
                        'outstanding_minor' => $locked->outstanding()->amountMinor,
                        'currency' => $payment->amount->currency->code,
                    ]),
                    // `recordOnce` although the guard above already makes
                    // this once-only: a replay finds the document `paid`, so
                    // `$arriving` is false and this branch does not run at
                    // all. Measured — breaking the key alone changes nothing,
                    // and the comment says so rather than letting a reader
                    // believe a test stands behind it. Kept because the
                    // once-only property should not depend on one condition
                    // two lines up staying true, and because its twin on the
                    // collection side is load-bearing: that one IS reached
                    // every pass of the dunning ladder.
                    'payment.money_exceeds_outstanding:'.$payment->id,
                );
            }

            // Once, whoever gets here. The settlement can be finished by the
            // call that made it, by a later call healing an interrupted one,
            // or — from M2.3 — by a webhook; announcing it twice makes the
            // ledger book the money twice.
            $this->outbox->recordOnce(
                new OutboxEvent('payment.succeeded', [
                    'payment_id' => $payment->id,
                    'billing_document_id' => $payment->billingDocumentId,
                    'customer_id' => $payment->customerId,
                    'amount_minor' => $payment->amount->amountMinor,
                    'currency' => $payment->amount->currency->code,
                ]),
                'payment.succeeded:'.$payment->id,
            );

            // HUMAN-QUEUE #96 (c): the provider's own cut, once known —
            // `recordOnce` so a payment that settles more than once (this
            // method's whole reason to tolerate a repeat) reports its fee
            // once, whichever pass first has it. Nothing at all when `$fee`
            // is null: no capability, no balance transaction expanded yet, or
            // the provider genuinely charged none — none of those is this
            // producer's call to guess at.
            if ($fee !== null) {
                $this->outbox->recordOnce(
                    new OutboxEvent(
                        FeeEvent::PSP_FEE_OBSERVED,
                        array_filter([
                            'payment_id' => $payment->id,
                            'fee_minor' => $fee->amountMinor,
                            'currency' => $fee->currency->code,
                            'occurred_at' => $payment->settledAt?->toIso8601String(),
                        ], static fn (mixed $value): bool => $value !== null),
                        // Deterministic (HUMAN-QUEUE #96 c, PR #91 B3): see
                        // FeeEvent's own docblock — `recordOnce`'s dedupe key
                        // only protects while this outbox row is still there,
                        // and a settlement healed on a much later pass would
                        // otherwise book the fee twice once it is pruned.
                        id: FeeEvent::idFor(FeeEvent::PSP_FEE_OBSERVED, $this->tenants->id(), $payment->id),
                    ),
                    'psp_fee.observed:'.$payment->id,
                );
            }
        });
    }

    /**
     * Money that arrived on a document closed without being paid, raised once.
     */
    private function raiseMoneyAfterClose(PaymentRef $payment, DocumentStatus $status): void
    {
        // Once per payment: a replayed notification must not raise it
        // again, in the outbox or in the audit.
        $first = $this->outbox->recordOnce(
            new OutboxEvent('payment.money_after_close', [
                'payment_id' => $payment->id,
                'payment_state' => $payment->state->value,
                'document_status' => $status->value,
                'billing_document_id' => $payment->billingDocumentId,
                'customer_id' => $payment->customerId,
                'amount_minor' => $payment->amount->amountMinor,
                'currency' => $payment->amount->currency->code,
            ]),
            'payment.money_after_close:document:'.$payment->id,
        );

        if ($first) {
            $this->audit->record(
                action: 'payment.money_after_close',
                resourceType: 'payment',
                resourceId: $payment->id,
                actor: $this->actors->actor(),
                changes: [
                    'document_status' => $status->value,
                    'billing_document_id' => $payment->billingDocumentId,
                    'amount_minor' => $payment->amount->amountMinor,
                    'currency' => $payment->amount->currency->code,
                ],
            );
        }

        $this->bookMoneyAfterClose($payment, $status);
    }

    /**
     * The money, booked — beside the alarm, not instead of it (HUMAN-QUEUE
     * #85, owner decision 2026-10-15). A void or fully credited document owes
     * nothing, so the money is owed back, and the runbook's refund clears
     * exactly that liability. A person still decides what happens next.
     *
     * Written off (#91): other income with the VAT restored, recorded by
     * Billing on the document — see `BillingDocuments::recordRecovery()`.
     *
     * Deterministic id and the settlement's own quotation, so a replay long
     * after the outbox row is pruned books nothing twice and converts at the
     * same rate.
     */
    private function bookMoneyAfterClose(PaymentRef $payment, DocumentStatus $status): void
    {
        if ($status === DocumentStatus::Uncollectible) {
            // A written-off claim (#91): Billing records it on the document,
            // under the lock its VAT reversal takes, once per payment.
            $this->documents->recordRecovery($payment->billingDocumentId, $payment->id, $payment->amount, $payment->settledAt);

            return;
        }

        if ($status !== DocumentStatus::Void && $status !== DocumentStatus::Credited) {
            return;
        }

        $this->outbox->recordOnce(
            new OutboxEvent(ClosedDocumentMoney::EVENT, [
                'payment_id' => $payment->id,
                'billing_document_id' => $payment->billingDocumentId,
                'amount_minor' => $payment->amount->amountMinor,
                'currency' => $payment->amount->currency->code,
                'ledger_fx_as_of' => ($payment->settledAt ?? Date::now())->toIso8601String(),
            ], id: ClosedDocumentMoney::idFor($this->tenants->id(), $payment->id)),
            ClosedDocumentMoney::EVENT.':'.$payment->id,
        );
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
            PaymentIntentStatus::Unknown => PaymentState::Unknown,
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
            detachedAt: $row->detached_at === null ? null : Carbon::parse((string) $row->detached_at),
            expMonth: $row->exp_month === null ? null : (int) $row->exp_month,
            expYear: $row->exp_year === null ? null : (int) $row->exp_year,
            provider: isset($row->provider) && is_string($row->provider) && $row->provider !== '' ? $row->provider : null,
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
        return $this->rows->paymentFrom($row);
    }

    private function refundFrom(object $row): RefundRef
    {
        return $this->rows->refundFrom($row);
    }

    /**
     * The gateway that owns an existing provider object (owner decision,
     * 2026-11-01): the one an event named while syncing, otherwise the owner
     * register's, otherwise the tenant's active one. Asking the active
     * gateway about a payment another gateway made is asking a stranger.
     */
    private function gatewayFor(string $reference): PaymentGateway
    {
        return $this->gateways->make($this->syncProvider ?? $this->providers->ofReference($reference));
    }

    /** The gateway that holds a stored card: its charges go there. */
    private function providerOfMethod(string $paymentMethodId): string
    {
        $provider = $this->table('payment_methods')->where('id', $paymentMethodId)->value('provider');

        return $this->cardProvider(is_string($provider) ? $provider : null);
    }

    /**
     * A card's gateway — except the Null driver's: a row stored while the
     * deployment ran on `null` names no real gateway, and such a card was
     * always charged through whatever the deployment charges through. Read
     * as "the active gateway", never as "charge it through the Null driver",
     * which would report a payment that moved no money.
     */
    private function cardProvider(?string $provider): string
    {
        return $provider === null || $provider === '' || $provider === 'null' ? $this->providerName() : $provider;
    }

    /** The gateway that made a payment's current intent: a refund goes back through it. */
    private function providerOfPayment(string $paymentId): string
    {
        $reference = $this->table('payments')->where('id', $paymentId)->value('gateway_reference');

        return is_string($reference) && $reference !== '' ? $this->providers->ofReference($reference) : $this->providerName();
    }

    private function gatewayOf(?string $provider): PaymentGateway
    {
        return $this->gateways->make($provider ?? $this->providerName());
    }

    /**
     * Whether the tenant's account with this provider still takes new money
     * (HUMAN-QUEUE #71 b). No account on record is not this guard's business —
     * the gateway's own `assertUsable` refuses that.
     */
    private function assertTakesNewCharges(?string $provider = null): void
    {
        $provider ??= $this->providerName();

        if (! $this->takesNewCharges($provider)) {
            throw GatewayTakesNoNewCharges::for($provider);
        }
    }

    /**
     * HUMAN-QUEUE #80 review (PR #100), (1c): the choke point itself — no
     * new off-session money for an offboarded tenant, whatever called this.
     */
    private function assertTenantActive(): void
    {
        if ($this->tenantStanding->isOffboarded()) {
            throw new TenantOffboarded('This tenant has been offboarded; no new charge is allowed.');
        }
    }

    public function takesNewChargesOn(string $paymentMethodId): bool
    {
        return $this->takesNewCharges($this->providerOfMethod($paymentMethodId));
    }

    public function takesNewCharges(?string $provider = null): bool
    {
        // The gateway that would take the money: a card's own (a renewal of a
        // card saved before the tenant moved gateways), else the active one —
        // asked in the same statement (the active account, or the configured
        // driver's while none is active), so the dunning pass keeps its count.
        $live = $this->tenants->mode()->isLive();

        if ($provider === 'null' || $provider === '') {
            // A card stored under the Null driver is charged through the active gateway.
            $provider = $this->providerName();
        }

        if ($provider === null) {
            // Every gateway the tenant charges through (`ChargingGateways`):
            // the dunning ladder holds when ANY of them is switched off.
            return ! ChargingGateways::scope($this->database->connection()->table('gateway_accounts as a'), 'a', $live, $this->providers->configured())
                ->whereNotNull('a.new_charges_stopped_at')
                ->exists();
        }

        return ! $this->table('gateway_accounts')
            ->where('provider', $provider)
            // The bound world's account: stopping live does not stop test.
            ->where('livemode', $this->tenants->mode()->isLive())
            ->whereNotNull('new_charges_stopped_at')
            ->exists();
    }

    /** The bound tenant's active gateway: where new money goes. */
    private function providerName(): string
    {
        return $this->providers->active();
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
