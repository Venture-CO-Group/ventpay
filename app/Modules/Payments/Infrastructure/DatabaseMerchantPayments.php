<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\ForbiddenMerchantTransition;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentFailureCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotFound;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotRefundable;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantReferenceReused;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundExceedsPayment;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeRefund;
use App\Modules\Payments\Domain\MerchantPayment\RefundOrigin;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\CurrencyMismatch;
use App\Modules\Platform\Domain\Money\Money;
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
 * It writes no ledger entry and no outbox event: the merchant's takings are
 * not Venture CO's money (ADR 0012 6.). The outgoing merchant events are the
 * V4 packets'; when they come, they are not ledger events either, and the
 * golden fixture says so.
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
    ) {}

    public function record(MerchantPaymentDraft $draft): string
    {
        $this->assertConnectAllowed('payment');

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
                'status' => MerchantPaymentStatus::RequiresPaymentMethod->value,
                'currency' => $draft->amount->currency->code,
                'amount_minor' => $draft->amount->amountMinor,
                'platform_fee_minor' => $fee->amountMinor,
                'off_session' => $draft->offSession,
                'external_ref' => $draft->externalRef,
                'provider' => $draft->provider,
                'checkout_reference' => $draft->checkoutReference,
                'intent_reference' => $draft->intentReference,
                'charge_reference' => $draft->chargeReference,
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

    public function openRefund(string $paymentId, Money $amount): string
    {
        $this->assertConnectAllowed('refund');

        // The row first, pending and without a provider reference: its id is
        // the provider idempotency key (ADR 0012 12.), and the "not more than
        // the charge" check runs BEFORE the money moves, under the lock.
        return $this->database->connection()->transaction(function () use ($paymentId, $amount): string {
            $payment = $this->lockedPayment($paymentId);

            return $this->insertRefund($payment, $amount, RefundOrigin::Api, MerchantRefundStatus::Pending, null);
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

                if ($from !== $draft->status && ! $from->canMoveTo($draft->status)) {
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

                if ($changes === []) {
                    return (string) $existing->id;
                }

                $this->table('merchant_disputes')->where('id', $existing->id)->update([
                    'status' => $draft->status->value,
                    'amount_minor' => $draft->amount->amountMinor,
                    'reason_code' => $draft->reason->value,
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
    private function insertRefund(object $payment, Money $amount, RefundOrigin $origin, MerchantRefundStatus $status, ?string $providerReference): string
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

    private function lockedPayment(string $id): object
    {
        if (! Str::isUuid($id)) {
            throw MerchantPaymentNotFound::for('payment');
        }

        return $this->table('merchant_payments')->where('id', $id)->lockForUpdate()->first()
            ?? throw MerchantPaymentNotFound::for('payment');
    }

    private function view(object $row): MerchantPaymentView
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
            offSession: (bool) $row->off_session,
            disputed: (bool) $row->disputed,
            failureCode: $row->failure_code === null ? null : MerchantPaymentFailureCode::from((string) $row->failure_code),
            externalRef: $row->external_ref === null ? null : (string) $row->external_ref,
            createdAt: new DateTimeImmutable((string) $row->created_at),
            succeededAt: $row->succeeded_at === null ? null : new DateTimeImmutable((string) $row->succeeded_at),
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
