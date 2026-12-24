<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutReadback;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutState;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\CardBrand;
use App\Modules\Payments\Domain\MerchantPayment\ForbiddenMerchantTransition;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentFailureCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentMethodView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotFound;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotRefundable;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPage;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantReferenceReused;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundExceedsPayment;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundView;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeRefund;
use App\Modules\Payments\Domain\MerchantPayment\RefundOrigin;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\CurrencyMismatch;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The merchant-money mirror on the bound tenant and world (ADR 0012 V2b).
 *
 * Every change to a payment's totals happens under a row lock on the payment:
 * two refunds read back at once must not both pass the "not more than the
 * charge" check, and each fee share is computed from the totals as they stand
 * — which is what keeps the shares summing to the fee.
 *
 * It writes no ledger entry: the merchant's takings are not Venture CO's
 * money (ADR 0012 6.). The outgoing `merchant_payment.*` events (V4a) go to
 * the consumer apps through the outbox; the ledger has no handler for them,
 * and the golden fixture says so.
 */
final class DatabaseMerchantPayments implements MerchantPayments
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
        private readonly Currencies $currencies,
        private readonly Repository $config,
        private readonly GatewayObjectOwners $owners,
        private readonly Outbox $outbox,
        private readonly ServiceClients $serviceClients,
        private readonly Customers $customers,
    ) {}

    public function record(MerchantPaymentDraft $draft): string
    {
        $this->assertConnectAllowed('payment');

        if (! in_array($draft->initialStatus, [MerchantPaymentStatus::RequiresPaymentMethod, MerchantPaymentStatus::Processing], true)
            || ($draft->initialStatus === MerchantPaymentStatus::Processing) !== ($draft->offSession && $draft->accountReference !== null)) {
            throw new InvalidArgumentException('A merchant payment is born gathering a card, or — an off-session charge on a named account — processing.');
        }

        // The one rounding of the fee, in one place.
        $fee = $draft->feeSchedule->feeFor($draft->amount);

        $id = (string) Str::uuid();
        $now = Carbon::now();

        $this->guarded(fn () => $this->database->connection()->transaction(function () use ($id, $draft, $fee, $now): void {
            $this->table('merchant_payments')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'merchant_id' => $draft->merchantId,
                'customer_id' => $draft->customerId,
                'payment_method_id' => $draft->paymentMethodId,
                'purpose' => $draft->purpose->value,
                'status' => $draft->initialStatus->value,
                'currency' => $draft->amount->currency->code,
                'amount_minor' => $draft->amount->amountMinor,
                'platform_fee_minor' => $fee->amountMinor,
                'off_session' => $draft->offSession,
                'guest_present' => $draft->guestPresent,
                'external_ref' => $draft->externalRef,
                'provider' => $draft->provider,
                'checkout_reference' => $draft->checkoutReference,
                'intent_reference' => $draft->intentReference,
                'charge_reference' => $draft->chargeReference,
                'save_for' => $draft->mandateOffer === null ? null : 'off_session',
                'mandate_text_version' => $draft->mandateOffer?->textVersion,
                'mandate_text' => $draft->mandateOffer?->text,
                'mandate_purposes' => $draft->mandateOffer === null ? null : json_encode($draft->mandateOffer->purposeValues(), JSON_THROW_ON_ERROR),
                'mandate_max_amount_minor' => $draft->mandateOffer?->maxAmount->amountMinor,
                'mandate_max_charges_per_day' => $draft->mandateOffer === null ? MandateOffer::DEFAULT_CHARGES_PER_DAY : $draft->mandateOffer->maxChargesPerDay,
                'description' => $draft->description,
                'success_url' => $draft->successUrl,
                'cancel_url' => $draft->cancelUrl,
                'account_reference' => $draft->accountReference,
                'request_key' => $draft->requestKey,
                'payment_link_id' => $draft->paymentLinkId,
                'mandate_accepted_at' => $draft->mandateOffer === null ? null : $draft->mandateAcceptedAt,
                'mandate_checkout_text' => $draft->mandateOffer === null ? null : $draft->mandateCheckoutText,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Amounts and purpose; no reference a guest could be found by.
            $this->audit->record(
                action: 'merchant_payment.recorded',
                resourceType: 'merchant_payment',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'merchant_id' => $draft->merchantId,
                    'purpose' => $draft->purpose->value,
                    'amount' => $draft->amount->toArray(),
                    'platform_fee' => $fee->toArray(),
                ],
            );
        }));

        return $id;
    }

    public function find(string $id): ?MerchantPaymentView
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $row = $this->table('merchant_payments')->where('id', $id)->first();

        return $row === null ? null : $this->view($row);
    }

    public function moveTo(string $id, MerchantPaymentStatus $to, ?MerchantPaymentFailureCode $failure = null): void
    {
        $this->assertConnectAllowed('payment update');

        $this->database->connection()->transaction(function () use ($id, $to, $failure): void {
            $row = $this->lockedPayment($id);
            $from = MerchantPaymentStatus::from((string) $row->status);

            // A redelivered read-back: the same state, or "succeeded" for a
            // payment whose refunds have moved it on (a provider's intent
            // stays succeeded after a refund).
            if ($from === $to || ($to === MerchantPaymentStatus::Succeeded && $from->isRefundState())) {
                return;
            }

            if (! $from->canMoveTo($to)) {
                throw ForbiddenMerchantTransition::between('payment', $from->value, $to->value);
            }

            $now = Carbon::now();

            $this->table('merchant_payments')->where('id', $id)->update([
                'status' => $to->value,
                'failure_code' => $to === MerchantPaymentStatus::Failed ? ($failure ?? MerchantPaymentFailureCode::Other)->value : null,
                'succeeded_at' => $to === MerchantPaymentStatus::Succeeded ? $now : null,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'merchant_payment.status_changed',
                resourceType: 'merchant_payment',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: ['from' => $from->value, 'to' => $to->value],
            );
        });
    }

    public function openRefund(string $paymentId, Money $amount, ?MerchantRefundReason $reason = null, ?string $requestKey = null): string
    {
        $this->assertConnectAllowed('refund');

        // The row first, pending and without a provider reference: its id is
        // the provider idempotency key (ADR 0012 12.), and the "not more than
        // the charge" check runs BEFORE the money moves, under the lock.
        return $this->database->connection()->transaction(function () use ($paymentId, $amount, $reason, $requestKey): string {
            $payment = $this->lockedPayment($paymentId);

            return $this->insertRefund($payment, $amount, RefundOrigin::Api, MerchantRefundStatus::Pending, null, $reason, $requestKey);
        });
    }

    public function attachRefundReference(string $refundId, string $providerReference): void
    {
        $this->assertConnectAllowed('refund update');

        $this->guarded(fn () => $this->database->connection()->transaction(function () use ($refundId, $providerReference): void {
            $refund = $this->lockedRefund($refundId);

            if ($refund->provider_reference !== null) {
                if ($refund->provider_reference !== $providerReference) {
                    throw MerchantReferenceReused::for('refund');
                }

                return;
            }

            $this->table('merchant_refunds')->where('id', $refund->id)->update([
                'provider_reference' => $providerReference,
                'updated_at' => Carbon::now(),
            ]);

            // The fact, not the reference: a provider id is not for the trail.
            $this->audit->record(
                action: 'merchant_refund.reference_attached',
                resourceType: 'merchant_refund',
                resourceId: (string) $refund->id,
                actor: $this->actors->actor(),
                changes: ['by' => 'provider_answer'],
            );
        }));
    }

    public function recordRefund(string $paymentId, MerchantRefundDraft $draft): string
    {
        $this->assertConnectAllowed('refund');

        return $this->guarded(fn (): string => $this->database->connection()->transaction(function () use ($paymentId, $draft): string {
            $payment = $this->lockedPayment($paymentId);

            if ($draft->amount->currency->code !== (string) $payment->currency) {
                throw CurrencyMismatch::between($this->currencies->get((string) $payment->currency), $draft->amount->currency);
            }

            $existing = $this->table('merchant_refunds')
                ->where('provider', $payment->provider)
                ->where('provider_reference', $draft->providerReference)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if (! $this->sameId((string) $existing->merchant_payment_id, $paymentId) || (int) $existing->amount_minor !== $draft->amount->amountMinor) {
                    throw MerchantReferenceReused::for('refund');
                }

                // The same refund, read back again: its status may have moved.
                $this->moveRefund($existing, $draft->status);

                return (string) $existing->id;
            }

            // A refund ventPay opened whose reference never got attached (the
            // process stopped between the provider call and the attach, or
            // the call timed out after the money moved): the read-back is
            // THAT refund, not a second one. Our own row, on our own known
            // charge, matched by amount — never by metadata (ADR 0012 11.).
            $opened = $this->table('merchant_refunds')
                ->where('merchant_payment_id', $payment->id)
                ->whereNull('provider_reference')
                ->where('origin', RefundOrigin::Api->value)
                ->where('status', MerchantRefundStatus::Pending->value)
                // Only a row whose call actually left can be the provider's
                // refund; one never sent is a different refund (review N1).
                ->whereNotNull('provider_called_at')
                ->where('amount_minor', $draft->amount->amountMinor)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($opened !== null) {
                $this->table('merchant_refunds')->where('id', $opened->id)->update([
                    'provider_reference' => $draft->providerReference,
                    'updated_at' => Carbon::now(),
                ]);

                $this->audit->record(
                    action: 'merchant_refund.reference_attached',
                    resourceType: 'merchant_refund',
                    resourceId: (string) $opened->id,
                    actor: $this->actors->actor(),
                    changes: ['by' => 'read_back'],
                );

                $this->moveRefund($opened, $draft->status);

                return (string) $opened->id;
            }

            return $this->insertRefund($payment, $draft->amount, $draft->origin, $draft->status, $draft->providerReference);
        }));
    }

    public function moveRefundTo(string $refundId, MerchantRefundStatus $to): void
    {
        $this->assertConnectAllowed('refund update');

        $this->database->connection()->transaction(function () use ($refundId, $to): void {
            // Locked, and read again under the lock: a status read before
            // another writer committed would let a forbidden move through.
            $this->moveRefund($this->lockedRefund($refundId), $to);
        });
    }

    public function recordDispute(string $paymentId, MerchantDisputeDraft $draft): string
    {
        $this->assertConnectAllowed('dispute');

        return $this->guarded(fn (): string => $this->database->connection()->transaction(function () use ($paymentId, $draft): string {
            $payment = $this->lockedPayment($paymentId);

            if ($draft->amount->currency->code !== (string) $payment->currency) {
                throw CurrencyMismatch::between($this->currencies->get((string) $payment->currency), $draft->amount->currency);
            }

            if ($draft->amount->amountMinor > (int) $payment->amount_minor) {
                throw new InvalidArgumentException('A dispute cannot exceed its payment.');
            }

            $existing = $this->table('merchant_disputes')
                ->where('provider', $payment->provider)
                ->where('provider_reference', $draft->providerReference)
                ->lockForUpdate()
                ->first();

            $now = Carbon::now();

            if ($existing !== null) {
                if (! $this->sameId((string) $existing->merchant_payment_id, $paymentId)) {
                    throw MerchantReferenceReused::for('dispute');
                }

                $from = MerchantDisputeStatus::from((string) $existing->status);
                $wasInquiry = (bool) $existing->is_inquiry;
                // An open inquiry may become a chargeback under the same id —
                // from any open state to any (review B2); never the reverse.
                $escalates = $wasInquiry && ! $draft->inquiry && ! $from->isClosed();

                if ((! $wasInquiry && $draft->inquiry)
                    || ($from !== $draft->status && ! $escalates && ! $from->canMoveTo($draft->status))) {
                    throw ForbiddenMerchantTransition::between('dispute', $from->value, $draft->status->value);
                }

                // The read-back's word on all three — and every difference in
                // the trail, the amount and the reason included: the provider
                // may settle part of a dispute, and a silent overwrite would
                // leave nobody able to say what it was before.
                $changes = [];

                if ($from !== $draft->status) {
                    $changes['status'] = ['from' => $from->value, 'to' => $draft->status->value];
                }

                if ((int) $existing->amount_minor !== $draft->amount->amountMinor) {
                    $changes['amount_minor'] = ['from' => (int) $existing->amount_minor, 'to' => $draft->amount->amountMinor];
                }

                if ((string) $existing->reason_code !== $draft->reason->value) {
                    $changes['reason_code'] = ['from' => (string) $existing->reason_code, 'to' => $draft->reason->value];
                }

                $dueBy = $draft->evidenceDueBy === null ? null : Carbon::instance($draft->evidenceDueBy);
                $storedDueBy = $existing->evidence_due_by === null ? null : Carbon::parse((string) $existing->evidence_due_by);

                if ($dueBy?->getTimestamp() !== $storedDueBy?->getTimestamp()) {
                    $changes['evidence_due_by'] = ['from' => $storedDueBy?->toIso8601String(), 'to' => $dueBy?->toIso8601String()];
                }

                // Once withdrawn, the money stays "was withdrawn": a later read
                // that no longer lists the movement does not rewrite history.
                $withdrawn = (bool) $existing->funds_withdrawn || $draft->fundsWithdrawn;

                if ($withdrawn !== (bool) $existing->funds_withdrawn) {
                    $changes['funds_withdrawn'] = ['from' => false, 'to' => true];
                }

                if ($escalates) {
                    $changes['is_inquiry'] = ['from' => true, 'to' => false];
                }

                if ($changes === []) {
                    return (string) $existing->id;
                }

                $this->table('merchant_disputes')->where('id', $existing->id)->update([
                    'is_inquiry' => $wasInquiry && ! $escalates,
                    'status' => $draft->status->value,
                    'amount_minor' => $draft->amount->amountMinor,
                    'reason_code' => $draft->reason->value,
                    'evidence_due_by' => $dueBy,
                    'funds_withdrawn' => $withdrawn,
                    'closed_at' => $draft->status->isClosed() ? ($existing->closed_at ?? $now) : null,
                    'updated_at' => $now,
                ]);

                $this->audit->record(
                    action: 'merchant_dispute.changed',
                    resourceType: 'merchant_dispute',
                    resourceId: (string) $existing->id,
                    actor: $this->actors->actor(),
                    changes: $changes,
                );

                if ($escalates) {
                    // The chargeback the inquiry became: announced once more,
                    // `inquiry: false`, with the deadline it carries.
                    $this->announceDispute((string) $existing->id, 'chargeback');
                }

                if (! $from->isClosed() && $draft->status->isClosed()) {
                    $this->announceDisputeClosed((string) $existing->id);
                }

                return (string) $existing->id;
            }

            $id = (string) Str::uuid();

            $this->table('merchant_disputes')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'merchant_payment_id' => $paymentId,
                'currency' => $draft->amount->currency->code,
                'amount_minor' => $draft->amount->amountMinor,
                'reason_code' => $draft->reason->value,
                'status' => $draft->status->value,
                'provider' => $payment->provider,
                'provider_reference' => $draft->providerReference,
                'evidence_due_by' => $draft->evidenceDueBy === null ? null : Carbon::instance($draft->evidenceDueBy),
                'funds_withdrawn' => $draft->fundsWithdrawn,
                'is_inquiry' => $draft->inquiry,
                'closed_at' => $draft->status->isClosed() ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->table('merchant_payments')->where('id', $paymentId)->update(['disputed' => true, 'updated_at' => $now]);

            $this->audit->record(
                action: 'merchant_dispute.recorded',
                resourceType: 'merchant_dispute',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'merchant_payment_id' => $paymentId,
                    'amount' => $draft->amount->toArray(),
                    'reason_code' => $draft->reason->value,
                    'status' => $draft->status->value,
                ],
            );

            $this->announceDispute($id);

            if ($draft->status->isClosed()) {
                $this->announceDisputeClosed($id);
            }

            return $id;
        }));
    }

    /**
     * Inside a transaction that holds the payment's lock.
     *
     * A refund that does not count (it arrives already failed or canceled) is
     * a provider fact, recorded as it is: no refundable-state or ceiling
     * check, and no fee share — it gave nothing back.
     */
    private function insertRefund(object $payment, Money $amount, RefundOrigin $origin, MerchantRefundStatus $status, ?string $providerReference, ?MerchantRefundReason $reason = null, ?string $requestKey = null): string
    {
        $currency = (string) $payment->currency;

        if ($amount->currency->code !== $currency) {
            throw CurrencyMismatch::between($this->currencies->get($currency), $amount->currency);
        }

        $feeShare = Money::zero($amount->currency);

        if ($status->counts()) {
            $paymentStatus = MerchantPaymentStatus::from((string) $payment->status);

            if (! $paymentStatus->isRefundable()) {
                throw MerchantPaymentNotRefundable::in($paymentStatus);
            }

            $charge = $this->money((int) $payment->amount_minor, $currency);
            $refunded = $this->money((int) $payment->amount_refunded_minor, $currency);

            if ($refunded->plus($amount)->isGreaterThan($charge)) {
                throw MerchantRefundExceedsPayment::forPayment();
            }

            $feeShare = PlatformFeeRefund::share(
                fee: $this->money((int) $payment->platform_fee_minor, $currency),
                amount: $charge,
                refundedSoFar: $refunded,
                feeRefundedSoFar: $this->money((int) $payment->platform_fee_refunded_minor, $currency),
                refund: $amount,
            );
        }

        $id = (string) Str::uuid();
        $now = Carbon::now();

        $this->table('merchant_refunds')->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'merchant_payment_id' => $payment->id,
            'currency' => $currency,
            'amount_minor' => $amount->amountMinor,
            'platform_fee_refunded_minor' => $feeShare->amountMinor,
            'status' => $status->value,
            'origin' => $origin->value,
            'provider' => $payment->provider,
            'provider_reference' => $providerReference,
            'reason' => $reason?->value,
            'request_key' => $requestKey,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'merchant_refund.recorded',
            resourceType: 'merchant_refund',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: [
                'merchant_payment_id' => (string) $payment->id,
                'amount' => $amount->toArray(),
                'platform_fee_refunded' => $feeShare->toArray(),
                'origin' => $origin->value,
                'status' => $status->value,
            ],
        );

        $this->recomputeTotals((string) $payment->id);

        if ($status === MerchantRefundStatus::Succeeded) {
            $this->announceRefund($id);
        }

        return $id;
    }

    /**
     * The refund, locked — after its payment, the order every writer takes.
     */
    private function lockedRefund(string $refundId): object
    {
        if (! Str::isUuid($refundId)) {
            throw MerchantPaymentNotFound::for('refund');
        }

        $paymentId = $this->table('merchant_refunds')->where('id', $refundId)->value('merchant_payment_id')
            ?? throw MerchantPaymentNotFound::for('refund');

        $this->lockedPayment((string) $paymentId);

        return $this->table('merchant_refunds')->where('id', $refundId)->lockForUpdate()->first()
            ?? throw MerchantPaymentNotFound::for('refund');
    }

    /**
     * A provider reference already mirrored — possibly by another tenant,
     * whose row RLS hides — is a resolution bug or a forged event, never a
     * merge and never a 500 that says where the other row lives.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function guarded(callable $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException $collision) {
            // Only a provider-reference key is that; anything else is a bug and stays loud.
            if (! str_contains($collision->getMessage(), 'reference_unique')) {
                throw $collision;
            }

            Log::warning('A merchant-mirror write collided with an existing provider reference.');

            throw MerchantReferenceReused::for('object');
        }
    }

    private function sameId(string $left, string $right): bool
    {
        return strtolower($left) === strtolower($right);
    }

    /**
     * Inside a transaction that holds the payment's lock.
     */
    private function moveRefund(object $refund, MerchantRefundStatus $to): void
    {
        $from = MerchantRefundStatus::from((string) $refund->status);

        if ($from === $to) {
            return;
        }

        if (! $from->canMoveTo($to)) {
            throw ForbiddenMerchantTransition::between('refund', $from->value, $to->value);
        }

        $this->table('merchant_refunds')->where('id', $refund->id)->update([
            'status' => $to->value,
            'updated_at' => Carbon::now(),
        ]);

        $this->audit->record(
            action: 'merchant_refund.status_changed',
            resourceType: 'merchant_refund',
            resourceId: (string) $refund->id,
            actor: $this->actors->actor(),
            changes: ['from' => $from->value, 'to' => $to->value],
        );

        $this->recomputeTotals((string) $refund->merchant_payment_id);

        if ($to === MerchantRefundStatus::Succeeded) {
            $this->announceRefund((string) $refund->id);
        }
    }

    /**
     * The payment's refunded totals and refund state, from its refunds that
     * count. A refund that came back no longer counts, and its fee share goes
     * with it — the next refund's share is then computed from these totals.
     */
    private function recomputeTotals(string $paymentId): void
    {
        $counting = array_map(
            fn (MerchantRefundStatus $status): string => $status->value,
            array_values(array_filter(MerchantRefundStatus::cases(), fn (MerchantRefundStatus $s): bool => $s->counts())),
        );

        /** @var object{refunded: int|string|null, fee: int|string|null} $totals */
        $totals = $this->table('merchant_refunds')
            ->where('merchant_payment_id', $paymentId)
            ->whereIn('status', $counting)
            ->selectRaw('coalesce(sum(amount_minor), 0) as refunded, coalesce(sum(platform_fee_refunded_minor), 0) as fee')
            ->first();

        $payment = $this->table('merchant_payments')->where('id', $paymentId)->first()
            ?? throw MerchantPaymentNotFound::for('payment');

        $refunded = (int) $totals->refunded;
        $current = MerchantPaymentStatus::from((string) $payment->status);

        // Only a payment whose money arrived has refund states. A refund read
        // back before its payment's own success (or one that arrived already
        // failed) moves the totals, never the payment's machine.
        if (! $current->isRefundable() && ! $current->isRefundState()) {
            $this->table('merchant_payments')->where('id', $paymentId)->update([
                'amount_refunded_minor' => $refunded,
                'platform_fee_refunded_minor' => (int) $totals->fee,
                'updated_at' => Carbon::now(),
            ]);

            return;
        }

        $status = match (true) {
            $refunded === 0 => MerchantPaymentStatus::Succeeded,
            $refunded >= (int) $payment->amount_minor => MerchantPaymentStatus::Refunded,
            default => MerchantPaymentStatus::PartiallyRefunded,
        };

        $this->table('merchant_payments')->where('id', $paymentId)->update([
            'amount_refunded_minor' => $refunded,
            'platform_fee_refunded_minor' => (int) $totals->fee,
            'status' => $status->value,
            'updated_at' => Carbon::now(),
        ]);

        $before = (string) $payment->status;

        if ($before !== $status->value) {
            $this->audit->record(
                action: 'merchant_payment.status_changed',
                resourceType: 'merchant_payment',
                resourceId: $paymentId,
                actor: $this->actors->actor(),
                changes: ['from' => $before, 'to' => $status->value, 'amount_refunded_minor' => $refunded],
            );
        }
    }

    public function attachCheckout(string $id, string $checkoutReference, string $accountReference): void
    {
        $this->assertConnectAllowed('payment update');

        $this->guarded(fn () => $this->database->connection()->transaction(function () use ($id, $checkoutReference, $accountReference): void {
            $row = $this->lockedPayment($id);

            if ($row->checkout_reference !== null) {
                if ((string) $row->checkout_reference !== $checkoutReference) {
                    throw MerchantReferenceReused::for('checkout');
                }

                return;
            }

            if ($row->account_reference !== null && (string) $row->account_reference !== $accountReference) {
                // An off-session payment's hosted page opens on the account
                // its charge was made on, never another (V4b).
                throw MerchantReferenceReused::for('account');
            }

            $this->table('merchant_payments')->where('id', $id)->update([
                'checkout_reference' => $checkoutReference,
                'account_reference' => $accountReference,
                'updated_at' => Carbon::now(),
            ]);

            // The one key an incoming Connect event may find its tenant by
            // (ADR 0012 11., B1): the provider's id, claimed in the same
            // transaction that stores it.
            $this->owners->claim($checkoutReference, GatewayObjectKind::CheckoutSession, (string) $row->provider);
        }));
    }

    public function findByCheckout(string $provider, string $checkoutReference): ?MerchantPaymentView
    {
        $row = $this->table('merchant_payments')
            ->where('provider', $provider)
            ->where('checkout_reference', $checkoutReference)
            ->first();

        return $row === null ? null : $this->view($row);
    }

    public function accountOf(string $id): ?string
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $account = $this->table('merchant_payments')->where('id', $id)->value('account_reference');

        return is_string($account) ? $account : null;
    }

    public function findVisible(string $id): ?MerchantPaymentView
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $row = $this->visible($this->table('merchant_payments'))->where('merchant_payments.id', $id)->first(['merchant_payments.*']);

        return $row === null ? null : $this->view($row);
    }

    public function page(?string $merchantId = null, ?string $externalRef = null, ?string $customerId = null, ?string $cursor = null, int $limit = 50): MerchantPaymentPage
    {
        $after = KeysetCursor::decode($cursor);

        if ($cursor !== null && $after === null) {
            throw new InvalidArgumentException('The cursor is not one this API issued.');
        }

        if ($merchantId !== null && ! Str::isUuid($merchantId)) {
            return new MerchantPaymentPage([], null);
        }

        $rows = $this->visible($this->table('merchant_payments'))
            ->when($merchantId !== null, fn (Builder $q) => $q->where('merchant_payments.merchant_id', $merchantId))
            ->when($externalRef !== null, fn (Builder $q) => $q->where('merchant_payments.external_ref', $externalRef))
            ->when($customerId !== null, fn (Builder $q) => $q->where('merchant_payments.customer_id', $customerId))
            ->when($after !== null, fn (Builder $q) => $q->whereRaw('(merchant_payments.created_at, merchant_payments.id) > (?, ?)', $after?->boundary() ?? []))
            ->orderBy('merchant_payments.created_at')
            ->orderBy('merchant_payments.id')
            ->limit($limit + 1)
            ->get(['merchant_payments.*'])
            ->all();

        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        $methods = $this->methodViews(array_values(array_filter(array_map(fn (object $row): ?string => $row->payment_method_id === null ? null : (string) $row->payment_method_id, $rows))));

        return new MerchantPaymentPage(
            payments: array_map(fn (object $row): MerchantPaymentView => $this->view($row, $methods), $rows),
            nextCursor: $more && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function settledBetween(\DateTimeInterface $since, \DateTimeInterface $before, ?string $cursor = null, int $limit = 200): MerchantPaymentPage
    {
        $after = KeysetCursor::decode($cursor);

        if ($cursor !== null && $after === null) {
            throw new InvalidArgumentException('The cursor is not one this API issued.');
        }

        $settled = [MerchantPaymentStatus::Succeeded->value, MerchantPaymentStatus::PartiallyRefunded->value, MerchantPaymentStatus::Refunded->value];

        $rows = $this->table('merchant_payments')
            ->whereIn('status', $settled)
            ->where('succeeded_at', '>=', Carbon::instance($since))
            ->where('succeeded_at', '<', Carbon::instance($before))
            ->when($after !== null, fn (Builder $q) => $q->whereRaw('(succeeded_at, id) > (?, ?)', $after?->boundary() ?? []))
            ->orderBy('succeeded_at')
            ->orderBy('id')
            ->limit(max(1, $limit) + 1)
            ->get()
            ->all();

        $more = count($rows) > max(1, $limit);
        $rows = array_slice($rows, 0, max(1, $limit));
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new MerchantPaymentPage(
            payments: array_map(fn (object $row): MerchantPaymentView => $this->view($row, []), $rows),
            nextCursor: $more && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->succeeded_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function settleCheckout(string $id, MerchantCheckoutReadback $readback): void
    {
        $this->assertConnectAllowed('payment update');

        $to = match ($readback->state) {
            MerchantCheckoutState::Open => null,
            MerchantCheckoutState::Processing => MerchantPaymentStatus::Processing,
            MerchantCheckoutState::Paid => MerchantPaymentStatus::Succeeded,
            MerchantCheckoutState::Failed => MerchantPaymentStatus::Failed,
            MerchantCheckoutState::Expired => MerchantPaymentStatus::Expired,
        };

        if ($to === null) {
            return;
        }

        $this->guarded(fn () => $this->database->connection()->transaction(function () use ($id, $to, $readback): void {
            $row = $this->lockedPayment($id);
            $from = MerchantPaymentStatus::from((string) $row->status);

            if ($from === $to || ($to === MerchantPaymentStatus::Succeeded && $from->isRefundState())) {
                return;
            }

            if (! $from->canMoveTo($to)) {
                // A late read of an older moment: the stored state is already
                // past it. Nothing to undo.
                Log::warning('A merchant checkout read-back would move a payment backwards; left as it is.', [
                    'merchant_payment_id' => $id, 'from' => $from->value, 'to' => $to->value,
                ]);

                return;
            }

            $now = Carbon::now();
            $failure = $to === MerchantPaymentStatus::Failed ? MerchantPaymentFailureCode::fromGateway($readback->failure) : null;

            $methodId = $to === MerchantPaymentStatus::Succeeded ? $this->keepCard($row, $readback, $now) : null;

            $this->table('merchant_payments')->where('id', $id)->update([
                'status' => $to->value,
                // Set on a failure, cleared otherwise.
                'failure_code' => $failure?->value,
                // Set on success only; a later state keeps the moment.
                'succeeded_at' => $to === MerchantPaymentStatus::Succeeded ? $now : $row->succeeded_at,
                // The first reference the provider gave stays — except that the
                // checkout which PAID names the charge the money is on: an
                // off-session payment the issuer sent to a hosted page (V4b)
                // keeps its refused intent until then, and a refund must reach
                // the charge that succeeded.
                'intent_reference' => $to === MerchantPaymentStatus::Succeeded && $readback->intentReference !== null
                    ? $readback->intentReference : ($row->intent_reference ?? $readback->intentReference),
                'charge_reference' => $to === MerchantPaymentStatus::Succeeded && $readback->chargeReference !== null
                    ? $readback->chargeReference : ($row->charge_reference ?? $readback->chargeReference),
                'payment_method_id' => $row->payment_method_id ?? $methodId,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'merchant_payment.status_changed',
                resourceType: 'merchant_payment',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: ['from' => $from->value, 'to' => $to->value],
            );

            if ($to === MerchantPaymentStatus::Succeeded || $to === MerchantPaymentStatus::Failed) {
                $this->announce($row, $to, $failure);
            }
        }));
    }

    /**
     * The guest's card, kept from the provider's confirmation only (12.3):
     * the payment asked to save it, the provider says it was set up for
     * off-session use and attached to the guest's customer on the merchant's
     * account, and the text the hosted page carried — read back, not assumed —
     * is the one offered. The
     * mandate row is written here, with the time of the confirmation; the
     * country of the guest's request is not known on this path and stays null
     * (never an IP — 12th prohibition).
     */
    private function keepCard(object $row, MerchantCheckoutReadback $readback, Carbon $now): ?string
    {
        if ($row->save_for === null) {
            return null;
        }

        $card = $readback->savedCard;

        if ($card === null || $card->paymentMethodToken === null || $card->customerReference === null
            || $card->lastFour === null || preg_match('/^[0-9]{4}\z/', $card->lastFour) !== 1
            || $card->expMonth === null || $card->expYear === null) {
            Log::warning('A merchant payment asked to save the card, and the provider did not confirm it was kept.', [
                'merchant_payment_id' => (string) $row->id,
            ]);

            return null;
        }

        // The confirmation the mandate stands on is the hosted page's own text
        // read back (12.3): whoever entered the card saw it beside the button.
        // On a payment link whose text is too long for that, the page shows a
        // versioned sentence naming the merchant and the text the guest
        // accepted on `/m/pay` — and THAT is what must come back (review B1).
        // No echo is no confirmation — the same as another text.
        $expected = $row->mandate_checkout_text !== null ? (string) $row->mandate_checkout_text : (string) $row->mandate_text;
        $acceptedOnOurPage = $row->payment_link_id !== null && $row->mandate_accepted_at !== null;

        if ($readback->shownMandateText === null) {
            Log::warning('The provider did not read back the mandate text the guest saw; the card is not kept.', [
                'merchant_payment_id' => (string) $row->id,
            ]);

            return null;
        }

        if ($readback->shownMandateText !== $expected) {
            Log::critical('The hosted page showed a mandate text other than the one offered; the card is not kept.', [
                'merchant_payment_id' => (string) $row->id,
            ]);

            return null;
        }

        $merchantId = (string) $row->merchant_id;
        $customerId = (string) $row->customer_id;

        // Every refusal before the first write: no orphan mandate, no
        // half-recorded guest.
        $known = $this->table('merchant_customers')
            ->where('merchant_id', $merchantId)
            ->where('customer_id', $customerId)
            ->first();

        if ($known !== null && (string) $known->provider_reference !== $card->customerReference) {
            Log::critical('A saved card belongs to a provider customer other than the guest\'s at this merchant; not kept.', [
                'merchant_payment_id' => (string) $row->id,
            ]);

            return null;
        }

        $existing = $this->table('merchant_payment_methods')
            ->where('merchant_id', $merchantId)
            ->where('provider_reference', $card->paymentMethodToken)
            ->first();

        if ($existing !== null && (string) $existing->customer_id !== $customerId) {
            Log::critical('A saved card is already on record for another guest at this merchant; not kept.', [
                'merchant_payment_id' => (string) $row->id,
            ]);

            return null;
        }

        if ($known === null) {
            $merchantCustomerId = (string) Str::uuid();

            $this->table('merchant_customers')->insert([
                'id' => $merchantCustomerId,
                'tenant_id' => $this->tenants->id(),
                'livemode' => $this->tenants->mode()->isLive(),
                'merchant_id' => $merchantId,
                'customer_id' => $customerId,
                'provider_reference' => $card->customerReference,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Who is now known at which merchant — not the provider's id.
            $this->audit->record(
                action: 'merchant_customer.recorded',
                resourceType: 'merchant_customer',
                resourceId: $merchantCustomerId,
                actor: $this->actors->actor(),
                changes: ['merchant_id' => $merchantId, 'customer_id' => $customerId],
            );
        }

        $mandateId = (string) Str::uuid();

        $this->table('merchant_mandates')->insert([
            'id' => $mandateId,
            'tenant_id' => $this->tenants->id(),
            'livemode' => $this->tenants->mode()->isLive(),
            'merchant_id' => $merchantId,
            'customer_id' => $customerId,
            'text_version' => (string) $row->mandate_text_version,
            'text' => (string) $row->mandate_text,
            'purposes' => (string) $row->mandate_purposes,
            'max_amount_minor' => (int) $row->mandate_max_amount_minor,
            'max_charges_per_day' => (int) $row->mandate_max_charges_per_day,
            'currency' => (string) $row->currency,
            'accepted_at' => $acceptedOnOurPage ? Carbon::parse((string) $row->mandate_accepted_at) : $now,
            // No geo source, and never from the IP (12th prohibition).
            'accepted_country' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($existing !== null) {
            // The same card saved again: the newer consent is the one in force.
            $this->table('merchant_payment_methods')->where('id', $existing->id)->update([
                'mandate_id' => $mandateId,
                'exp_month' => $card->expMonth,
                'exp_year' => $card->expYear,
                'detached_at' => null,
                'updated_at' => $now,
            ]);
            $methodId = (string) $existing->id;
        } else {
            $methodId = (string) Str::uuid();

            $this->table('merchant_payment_methods')->insert([
                'id' => $methodId,
                'tenant_id' => $this->tenants->id(),
                'livemode' => $this->tenants->mode()->isLive(),
                'merchant_id' => $merchantId,
                'customer_id' => $customerId,
                'mandate_id' => $mandateId,
                'scope' => 'merchant',
                'type' => 'card',
                'brand' => (CardBrand::tryFrom((string) $card->brand) ?? CardBrand::Other)->value,
                'last4' => $card->lastFour,
                'exp_month' => $card->expMonth,
                'exp_year' => $card->expYear,
                'provider_reference' => $card->paymentMethodToken,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // What was agreed to and for what — no card detail, no reference.
        $this->audit->record(
            action: 'merchant_mandate.recorded',
            resourceType: 'merchant_mandate',
            resourceId: $mandateId,
            actor: $this->actors->actor(),
            changes: [
                'merchant_id' => $merchantId,
                'text_version' => (string) $row->mandate_text_version,
                'max_amount_minor' => (int) $row->mandate_max_amount_minor,
                'max_charges_per_day' => (int) $row->mandate_max_charges_per_day,
                'currency' => (string) $row->currency,
            ],
        );

        return $methodId;
    }

    public function attachIntent(string $id, string $intentReference, string $accountReference): void
    {
        $this->assertConnectAllowed('payment update');

        $this->guarded(fn () => $this->database->connection()->transaction(function () use ($id, $intentReference, $accountReference): void {
            $row = $this->lockedPayment($id);

            if ($row->intent_reference !== null) {
                if ((string) $row->intent_reference !== $intentReference || (string) $row->account_reference !== $accountReference) {
                    throw MerchantReferenceReused::for('charge');
                }

                return;
            }

            if ($row->account_reference !== null && (string) $row->account_reference !== $accountReference) {
                throw MerchantReferenceReused::for('account');
            }

            $this->table('merchant_payments')->where('id', $id)->update([
                'intent_reference' => $intentReference,
                'account_reference' => $accountReference,
                'updated_at' => Carbon::now(),
            ]);
        }));
    }

    public function settleIntent(string $id, MerchantIntentReadback $readback): void
    {
        $this->assertConnectAllowed('payment update');

        $to = match ($readback->state) {
            MerchantIntentState::Processing => MerchantPaymentStatus::Processing,
            MerchantIntentState::Succeeded => MerchantPaymentStatus::Succeeded,
            MerchantIntentState::RequiresAction => MerchantPaymentStatus::RequiresAction,
            MerchantIntentState::Failed => MerchantPaymentStatus::Failed,
            MerchantIntentState::Canceled => MerchantPaymentStatus::Canceled,
        };

        $this->guarded(fn () => $this->database->connection()->transaction(function () use ($id, $to, $readback): void {
            $row = $this->lockedPayment($id);
            $from = MerchantPaymentStatus::from((string) $row->status);

            if ($row->intent_reference === null || (string) $row->intent_reference !== $readback->reference) {
                // Only the charge stored on this payment speaks for it (B1).
                throw MerchantReferenceReused::for('charge');
            }

            if ($from === $to || ($to === MerchantPaymentStatus::Succeeded && $from->isRefundState())) {
                return;
            }

            if (! $from->canMoveTo($to)) {
                // A late read of an older moment, or a refused intent the
                // guest has since paid past on the hosted page.
                Log::warning('A merchant charge read-back would move a payment backwards; left as it is.', [
                    'merchant_payment_id' => $id, 'from' => $from->value, 'to' => $to->value,
                ]);

                return;
            }

            $now = Carbon::now();
            $failure = $to === MerchantPaymentStatus::Failed ? MerchantPaymentFailureCode::fromGateway($readback->failure) : null;

            $this->table('merchant_payments')->where('id', $id)->update([
                'status' => $to->value,
                'failure_code' => $failure?->value,
                'succeeded_at' => $to === MerchantPaymentStatus::Succeeded ? $now : $row->succeeded_at,
                'charge_reference' => $row->charge_reference ?? $readback->chargeReference,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'merchant_payment.status_changed',
                resourceType: 'merchant_payment',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: ['from' => $from->value, 'to' => $to->value],
            );

            if ($to === MerchantPaymentStatus::Succeeded || $to === MerchantPaymentStatus::Failed) {
                $this->announce($row, $to, $failure);
            }
        }));
    }

    public function refuse(string $id, MerchantPaymentFailureCode $failure): void
    {
        $this->assertConnectAllowed('payment update');

        $this->database->connection()->transaction(function () use ($id, $failure): void {
            $row = $this->lockedPayment($id);
            $from = MerchantPaymentStatus::from((string) $row->status);

            if ($from === MerchantPaymentStatus::Failed) {
                return;
            }

            if (! $from->canMoveTo(MerchantPaymentStatus::Failed)) {
                throw ForbiddenMerchantTransition::between('payment', $from->value, MerchantPaymentStatus::Failed->value);
            }

            $this->table('merchant_payments')->where('id', $id)->update([
                'status' => MerchantPaymentStatus::Failed->value,
                'failure_code' => $failure->value,
                'updated_at' => Carbon::now(),
            ]);

            $this->audit->record(
                action: 'merchant_payment.status_changed',
                resourceType: 'merchant_payment',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: ['from' => $from->value, 'to' => MerchantPaymentStatus::Failed->value],
            );

            $this->announce($row, MerchantPaymentStatus::Failed, $failure);
        });
    }

    public function requireAction(string $id, string $actionUrl): void
    {
        $this->assertConnectAllowed('payment update');

        $row = $this->table('merchant_payments')->where('id', $id)->first() ?? throw MerchantPaymentNotFound::for('payment');

        $this->outbox->recordOnce(
            new OutboxEvent('merchant_payment.requires_action', $this->eventPayload($row, MerchantPaymentStatus::RequiresAction) + [
                // ventPay's own short-lived address, never the provider's.
                'action_url' => $actionUrl,
            ]),
            // Hashed: the dedupe key carries no capability of its own.
            'merchant_payment.requires_action:'.$id.':'.substr(hash('sha256', $actionUrl), 0, 16),
        );
    }

    public function findByIntent(string $provider, string $intentReference): ?MerchantPaymentView
    {
        $row = $this->table('merchant_payments')
            ->where('provider', $provider)
            ->where('intent_reference', $intentReference)
            ->first();

        return $row === null ? null : $this->view($row);
    }

    public function findByCharge(string $provider, string $accountReference, string $chargeReference): ?MerchantPaymentView
    {
        $row = $this->table('merchant_payments')
            ->where('provider', $provider)
            ->where('account_reference', $accountReference)
            ->where('charge_reference', $chargeReference)
            ->first();

        return $row === null ? null : $this->view($row);
    }

    public function findByRequestKey(string $requestKey): ?MerchantPaymentView
    {
        $row = $this->table('merchant_payments')->where('request_key', $requestKey)->first();

        return $row === null ? null : $this->view($row);
    }

    public function findRefundByRequestKey(string $requestKey): ?MerchantRefundView
    {
        $id = $this->table('merchant_refunds')->where('request_key', $requestKey)->value('id');

        return $id === null ? null : $this->findRefund((string) $id);
    }

    public function markRefundSent(string $refundId): void
    {
        $this->table('merchant_refunds')->where('id', $refundId)->whereNull('provider_called_at')
            ->update(['provider_called_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    public function flagForAttention(string $id): bool
    {
        return $this->database->connection()->transaction(function () use ($id): bool {
            $flagged = $this->table('merchant_payments')->where('id', $id)->whereNull('needs_attention_at')
                ->update(['needs_attention_at' => Carbon::now(), 'updated_at' => Carbon::now()]) === 1;

            if ($flagged) {
                $this->audit->record(
                    action: 'merchant_payment.needs_attention',
                    resourceType: 'merchant_payment',
                    resourceId: $id,
                    actor: $this->actors->actor(),
                    changes: ['by' => 'sweeper'],
                );
            }

            return $flagged;
        });
    }

    public function refundsOf(string $paymentId): array
    {
        if (! Str::isUuid($paymentId)) {
            return [];
        }

        // One query, not one per refund.
        return array_map(
            fn (object $row): MerchantRefundView => $this->refundView($row),
            $this->table('merchant_refunds')->where('merchant_payment_id', $paymentId)->orderBy('created_at')->orderBy('id')->get()->all(),
        );
    }

    public function findRefund(string $refundId): ?MerchantRefundView
    {
        if (! Str::isUuid($refundId)) {
            return null;
        }

        $row = $this->table('merchant_refunds')->where('id', $refundId)->first();

        return $row === null ? null : $this->refundView($row);
    }

    private function refundView(object $row): MerchantRefundView
    {
        $currency = (string) $row->currency;

        return new MerchantRefundView(
            id: (string) $row->id,
            paymentId: (string) $row->merchant_payment_id,
            amount: $this->money((int) $row->amount_minor, $currency),
            platformFeeRefunded: $this->money((int) $row->platform_fee_refunded_minor, $currency),
            status: MerchantRefundStatus::from((string) $row->status),
            origin: RefundOrigin::from((string) $row->origin),
            reason: $row->reason === null ? null : MerchantRefundReason::from((string) $row->reason),
            createdAt: new DateTimeImmutable((string) $row->created_at),
        );
    }

    /**
     * `merchant_payment.refunded` (ADR 0012 13.): once per refund, when its
     * money counts as given back — ventPay's own refund or one the merchant
     * gave on the provider's dashboard (`origin: provider`). In the same
     * transaction as the state it announces, after the totals moved.
     */
    private function announceRefund(string $refundId): void
    {
        $refund = $this->table('merchant_refunds')->where('id', $refundId)->first() ?? throw MerchantPaymentNotFound::for('refund');
        $payment = $this->table('merchant_payments')->where('id', $refund->merchant_payment_id)->first() ?? throw MerchantPaymentNotFound::for('payment');

        $this->outbox->recordOnce(
            new OutboxEvent('merchant_payment.refunded', $this->eventPayload($payment, MerchantPaymentStatus::from((string) $payment->status)) + [
                'merchant_refund_id' => (string) $refund->id,
                'refund_amount_minor' => (int) $refund->amount_minor,
                'amount_refunded_minor' => (int) $payment->amount_refunded_minor,
                'origin' => (string) $refund->origin,
            ]),
            'merchant_payment.refunded:'.$refundId,
        );
    }

    /**
     * `merchant_payment.disputed` (ADR 0012 13., V4c): once per dispute, when
     * the mirror first learns of it. `status` stays the PAYMENT's, as on every
     * `merchant_payment.*` event; the dispute's own status, reason and amount
     * travel as `dispute_status`, `reason_code` and `dispute_amount_minor` —
     * ventPay's closed lists, never the provider's words.
     */
    private function announceDispute(string $disputeId, ?string $stage = null): void
    {
        $dispute = $this->table('merchant_disputes')->where('id', $disputeId)->first() ?? throw MerchantPaymentNotFound::for('dispute');
        $payment = $this->table('merchant_payments')->where('id', $dispute->merchant_payment_id)->first() ?? throw MerchantPaymentNotFound::for('payment');

        $this->outbox->recordOnce(
            new OutboxEvent('merchant_payment.disputed', $this->eventPayload($payment, MerchantPaymentStatus::from((string) $payment->status)) + [
                'merchant_dispute_id' => (string) $dispute->id,
                'dispute_status' => (string) $dispute->status,
                'reason_code' => (string) $dispute->reason_code,
                'dispute_amount_minor' => (int) $dispute->amount_minor,
                'evidence_due_by' => $dispute->evidence_due_by === null ? null : Carbon::parse((string) $dispute->evidence_due_by)->toIso8601ZuluString(),
                'inquiry' => (bool) $dispute->is_inquiry,
            ]),
            'merchant_payment.disputed:'.$disputeId.($stage === null ? '' : ':'.$stage),
        );
    }

    /**
     * `merchant_dispute.closed` (ADR 0012 13., V4c): once per dispute, when it
     * closes. `funds_withdrawn` false is an inquiry that closed without a
     * chargeback — no money ever left (the platform's
     * `dispute.won.funds_withdrawn`, webhook-consumers 3.0.2).
     */
    private function announceDisputeClosed(string $disputeId): void
    {
        $dispute = $this->table('merchant_disputes')->where('id', $disputeId)->first() ?? throw MerchantPaymentNotFound::for('dispute');
        $payment = $this->table('merchant_payments')->where('id', $dispute->merchant_payment_id)->first() ?? throw MerchantPaymentNotFound::for('payment');
        $base = $this->eventPayload($payment, MerchantPaymentStatus::from((string) $payment->status));

        $this->outbox->recordOnce(
            new OutboxEvent('merchant_dispute.closed', [
                'merchant_dispute_id' => (string) $dispute->id,
                'merchant_payment_id' => $base['merchant_payment_id'],
                'merchant_id' => $base['merchant_id'],
                'outcome' => (string) $dispute->status,
                'funds_withdrawn' => (bool) $dispute->funds_withdrawn,
                'dispute_amount_minor' => (int) $dispute->amount_minor,
                'currency' => (string) $dispute->currency,
                'external_ref' => $base['external_ref'],
                'customer_ref' => $base['customer_ref'],
                'merchant_ref' => $base['merchant_ref'],
            ]),
            'merchant_dispute.closed:'.$disputeId,
        );
    }

    /**
     * `merchant_payment.succeeded` / `.failed` (ADR 0012 13.), in the same
     * transaction as the state it announces. Scalars only; `customer_ref` and
     * `merchant_ref` both fall under the endpoint's prefix filter.
     */
    private function announce(object $row, MerchantPaymentStatus $to, ?MerchantPaymentFailureCode $failure): void
    {
        $payload = $this->eventPayload($row, $to);

        if ($to === MerchantPaymentStatus::Failed) {
            $payload['failure_code'] = $failure?->value;
        }

        $this->outbox->record(new OutboxEvent(
            $to === MerchantPaymentStatus::Succeeded ? 'merchant_payment.succeeded' : 'merchant_payment.failed',
            $payload,
        ));
    }

    /**
     * The scalars every `merchant_payment.*` event carries. The published
     * field list orders them; `customer_ref` and `merchant_ref` both fall
     * under the endpoint's prefix filter.
     *
     * @return array<string, mixed>
     */
    private function eventPayload(object $row, MerchantPaymentStatus $status): array
    {
        $customerRef = $this->customers->externalRefOf((string) $row->customer_id);
        $merchantRef = $this->table('merchants')->where('id', $row->merchant_id)->value('external_ref');

        return [
            'merchant_payment_id' => (string) $row->id,
            'merchant_id' => (string) $row->merchant_id,
            'status' => $status->value,
            'purpose' => (string) $row->purpose,
            'amount_minor' => (int) $row->amount_minor,
            'currency' => (string) $row->currency,
            'external_ref' => $row->external_ref === null ? null : (string) $row->external_ref,
            'customer_ref' => is_string($customerRef) ? $customerRef : null,
            'merchant_ref' => is_string($merchantRef) ? $merchantRef : null,
        ];
    }

    /**
     * The cards behind a set of payments, with their mandates' times, in two
     * queries whatever the number of payments.
     *
     * @param  list<string>  $methodIds
     * @return array<string, MerchantPaymentMethodView>
     */
    private function methodViews(array $methodIds): array
    {
        if ($methodIds === []) {
            return [];
        }

        $methods = $this->table('merchant_payment_methods')->whereIn('id', array_values(array_unique($methodIds)))->get()->all();
        $acceptedAt = $this->table('merchant_mandates')
            ->whereIn('id', array_map(fn (object $m): string => (string) $m->mandate_id, $methods))
            ->pluck('accepted_at', 'id')
            ->all();

        $views = [];

        foreach ($methods as $method) {
            $views[(string) $method->id] = new MerchantPaymentMethodView(
                id: (string) $method->id,
                scope: (string) $method->scope,
                brand: CardBrand::from((string) $method->brand),
                last4: (string) $method->last4,
                expMonth: (int) $method->exp_month,
                expYear: (int) $method->exp_year,
                mandateRecordedAt: new DateTimeImmutable((string) $acceptedAt[(string) $method->mandate_id]),
            );
        }

        return $views;
    }

    /**
     * What the CURRENT caller may see, through the merchant's own reference:
     * the same prefix rule as `/v1/merchants` (ADR 0012 13.).
     */
    private function visible(Builder $query): Builder
    {
        $actor = $this->actors->actor();

        if ($actor->type === 'system' || $actor->type === 'member') {
            return $query;
        }

        $prefix = $actor->type === 'service_client' && $actor->id !== null
            ? $this->serviceClients->find($actor->id)->customerRefPrefix ?? null
            : null;

        if ($prefix === null) {
            return $query->whereRaw('false');
        }

        // `starts_with`, not `like`: no wildcard and no escape character.
        return $query->whereExists(fn (Builder $q) => $q->from('merchants')
            ->whereColumn('merchants.id', 'merchant_payments.merchant_id')
            ->whereRaw('starts_with(merchants.external_ref, ?)', [$prefix.':']));
    }

    private function lockedPayment(string $id): object
    {
        if (! Str::isUuid($id)) {
            throw MerchantPaymentNotFound::for('payment');
        }

        return $this->table('merchant_payments')->where('id', $id)->lockForUpdate()->first()
            ?? throw MerchantPaymentNotFound::for('payment');
    }

    /**
     * @param  array<string, MerchantPaymentMethodView>|null  $methods  preloaded for a page; null reads the one card
     */
    private function view(object $row, ?array $methods = null): MerchantPaymentView
    {
        $currency = (string) $row->currency;

        return new MerchantPaymentView(
            id: (string) $row->id,
            merchantId: (string) $row->merchant_id,
            customerId: (string) $row->customer_id,
            purpose: MerchantPaymentPurpose::from((string) $row->purpose),
            status: MerchantPaymentStatus::from((string) $row->status),
            amount: $this->money((int) $row->amount_minor, $currency),
            amountRefunded: $this->money((int) $row->amount_refunded_minor, $currency),
            platformFee: $this->money((int) $row->platform_fee_minor, $currency),
            platformFeeRefunded: $this->money((int) $row->platform_fee_refunded_minor, $currency),
            // What `/v1` says: a guest-present charge is not off-session, however
            // it is settled (V6b).
            offSession: (bool) $row->off_session && ! (bool) $row->guest_present,
            disputed: (bool) $row->disputed,
            failureCode: $row->failure_code === null ? null : MerchantPaymentFailureCode::from((string) $row->failure_code),
            externalRef: $row->external_ref === null ? null : (string) $row->external_ref,
            createdAt: new DateTimeImmutable((string) $row->created_at),
            succeededAt: $row->succeeded_at === null ? null : new DateTimeImmutable((string) $row->succeeded_at),
            paymentMethod: $row->payment_method_id === null ? null
                : ($methods === null ? $this->methodViews([(string) $row->payment_method_id]) : $methods)[(string) $row->payment_method_id] ?? null,
            viaIntent: (bool) $row->off_session,
            guestPresent: (bool) $row->guest_present,
        );
    }

    private function money(int $amountMinor, string $currency): Money
    {
        return Money::of($amountMinor, $this->currencies->get($currency));
    }

    private function assertConnectAllowed(string $operation): void
    {
        if ($this->tenants->mode()->isLive() && $this->config->get('ventpay.live.connect') !== true) {
            throw ConnectNotLive::of("{$operation} mirroring");
        }
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
