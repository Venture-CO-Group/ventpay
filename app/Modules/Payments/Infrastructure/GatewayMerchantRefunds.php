<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Gateway\MerchantRefundReadback;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotFound;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotRefundable;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundExceedsPayment;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundRefused;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundView;
use App\Modules\Payments\Domain\MerchantPayment\RefundOrigin;
use App\Modules\Payments\Domain\MerchantPayment\RequestKeyReused;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Connect V4b: refunds of merchant payments (ADR 0012 2., 11.), on the
 * merchant's account, mirrored without a ledger entry.
 *
 * A refund ventPay starts is a row first — pending, without a provider
 * reference — so its id is the provider key (`merchant-refund:<id>`) and the
 * "not more than the charge" check runs before the money moves (V2b). No
 * answer leaves it pending, and the request is answered with it: the
 * caller's key is remembered, a retry cannot refund twice, and the sweeper
 * replays the SAME key while the provider remembers it.
 *
 * A refund the merchant gave on the provider's dashboard is mirrored as
 * `origin: provider` — but only on a charge ventPay made (ADR 0012 11.): the
 * merchant's own sales are not ventPay's business and never enter the mirror.
 */
final readonly class GatewayMerchantRefunds implements MerchantRefunds
{
    /** The provider's 24-hour memory of a key, less an hour (see GatewayMerchantCharges). */
    private const REPLAY_WINDOW_HOURS = 23;

    public function __construct(
        private DatabaseManager $database,
        private MerchantPayments $payments,
        private GatewayFactory $gateways,
        private TenantContext $tenants,
        private Repository $config,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function refund(string $paymentId, ?Money $amount, ?MerchantRefundReason $reason, ?string $requestKey = null): MerchantRefundView
    {
        if ($this->tenants->mode()->isLive() && $this->config->get('ventpay.live.connect') !== true) {
            throw ConnectNotLive::of('refund');
        }

        if ($requestKey !== null && ($existing = $this->payments->findRefundByRequestKey($requestKey)) !== null) {
            return $this->already($existing, $paymentId, $amount, $reason);
        }

        $payment = $this->payments->find($paymentId) ?? throw MerchantPaymentNotFound::for('payment');
        $row = $this->table('merchant_payments')->where('id', $payment->id)->first() ?? throw MerchantPaymentNotFound::for('payment');

        // Money that arrived through a charge ventPay knows; anything else has
        // nothing to refund.
        if (! $payment->status->isRefundable() || $row->intent_reference === null || $row->account_reference === null) {
            throw MerchantPaymentNotRefundable::in($payment->status);
        }

        try {
            $id = $this->payments->openRefund($payment->id, $amount ?? $payment->amount->minus($payment->amountRefunded), $reason, $requestKey);
        } catch (UniqueConstraintViolationException $race) {
            $existing = $requestKey === null ? null : $this->payments->findRefundByRequestKey($requestKey);

            if ($existing === null) {
                throw $race;
            }

            return $this->already($existing, $paymentId, $amount, $reason);
        }

        $this->call($id, $payment, (string) $row->provider, (string) $row->account_reference, (string) $row->intent_reference, $reason);

        return $this->payments->findRefund($id) ?? throw MerchantPaymentNotFound::for('refund');
    }

    public function syncRefund(string $provider, string $accountReference, string $refundReference, bool $livemode): CheckoutSettlement
    {
        $read = $this->gatewayFor($provider)->retrieveMerchantRefund($accountReference, $refundReference);

        return $this->mirror($provider, $accountReference, [$read], $livemode, null);
    }

    public function syncChargeRefunds(string $provider, string $accountReference, string $chargeReference, bool $livemode): CheckoutSettlement
    {
        // Ours, or nobody asks the provider about it.
        $payment = $this->payments->findByCharge($provider, $accountReference, $chargeReference);

        if ($payment === null) {
            return CheckoutSettlement::Unknown;
        }

        $reads = $this->gatewayFor($provider)->listMerchantChargeRefunds($accountReference, $chargeReference);

        return $this->mirror($provider, $accountReference, $reads, $livemode, $payment);
    }

    public function sweep(): array
    {
        $counts = ['replayed' => 0, 'canceled' => 0, 'failed' => 0];
        $now = Carbon::now();
        $after = max(1, (int) $this->config->get('ventpay.connect.sweep_after_minutes', 10));

        $opened = $this->table('merchant_refunds')
            ->where('origin', RefundOrigin::Api->value)
            ->where('status', MerchantRefundStatus::Pending->value)
            ->whereNull('provider_reference')
            ->whereNull('needs_attention_at')
            ->where('created_at', '<', $now->copy()->subMinutes($after))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($opened as $refund) {
            $id = (string) $refund->id;

            try {
                $payment = $this->payments->find((string) $refund->merchant_payment_id) ?? throw MerchantPaymentNotFound::for('payment');
                $row = $this->table('merchant_payments')->where('id', $payment->id)->first() ?? throw MerchantPaymentNotFound::for('payment');
                $provider = (string) $row->provider;
                $account = (string) $row->account_reference;

                if (Carbon::parse((string) $refund->created_at)->gte($now->copy()->subHours(self::REPLAY_WINDOW_HOURS))) {
                    $reason = $refund->reason === null ? null : MerchantRefundReason::from((string) $refund->reason);
                    $this->call($id, $payment, $provider, $account, (string) $row->intent_reference, $reason, replay: true);
                    $counts['replayed']++;

                    continue;
                }

                // Past the key's memory: the provider's complete list of the
                // charge's refunds decides. One of ours is adopted by its
                // amount (V2b); none at all means it never happened.
                if ($row->charge_reference === null) {
                    throw MerchantPaymentNotFound::for('charge');
                }

                $this->syncChargeRefunds($provider, $account, (string) $row->charge_reference, $this->tenants->mode()->isLive());

                if ($this->table('merchant_refunds')->where('id', $id)->whereNull('provider_reference')->where('status', MerchantRefundStatus::Pending->value)->exists()) {
                    $this->payments->moveRefundTo($id, MerchantRefundStatus::Canceled);
                    $counts['canceled']++;
                    Log::warning('An opened merchant refund the provider never made was canceled.', ['merchant_refund_id' => $id]);
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('An opened merchant refund could not be swept.', ['merchant_refund_id' => $id, 'exception' => $e::class]);
            }
        }

        return $counts;
    }

    public function reconcile(DateTimeInterface $since): array
    {
        $counts = ['read' => 0, 'failed' => 0];
        $live = $this->tenants->mode()->isLive();

        // Every charge of OURS that moved money, by the reference ventPay
        // stored — the merchant's own sales are never asked about.
        $charges = $this->table('merchant_payments')
            ->whereNotNull('account_reference')
            ->whereNotNull('charge_reference')
            ->whereIn('status', [
                MerchantPaymentStatus::Succeeded->value,
                MerchantPaymentStatus::PartiallyRefunded->value,
                MerchantPaymentStatus::Refunded->value,
            ])
            ->where('created_at', '>=', $since)
            // Newest first, a bounded number a run (S11): the provider's rate
            // limit is shared with every live call. What a run does not reach
            // waits for the events and the next run (BACKLOG V4b-utó).
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, (int) $this->config->get('ventpay.connect.reconcile_ceiling', 500)))
            ->get(['id', 'provider', 'account_reference', 'charge_reference']);

        foreach ($charges as $row) {
            $counts['read']++;

            try {
                $outcome = $this->syncChargeRefunds((string) $row->provider, (string) $row->account_reference, (string) $row->charge_reference, $live);

                if ($outcome !== CheckoutSettlement::Settled) {
                    $counts['failed']++;
                    Log::error('A merchant charge\'s refunds did not reconcile with their read-back.', ['merchant_payment_id' => (string) $row->id, 'outcome' => $outcome->name]);
                }
            } catch (GatewayCallFailed $e) {
                if (in_array($e->failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)) {
                    // Rate-limited or unreachable: nothing is wrong with the
                    // charge. The rest waits for the next run.
                    Log::warning('Reconciling merchant refunds stopped: the provider did not answer; the next run continues.', ['merchant_payment_id' => (string) $row->id]);

                    break;
                }

                $counts['failed']++;
                Log::error('A merchant charge\'s refunds could not be reconciled.', ['merchant_payment_id' => (string) $row->id, 'exception' => $e::class]);
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('A merchant charge\'s refunds could not be reconciled.', ['merchant_payment_id' => (string) $row->id, 'exception' => $e::class]);
            }
        }

        return $counts;
    }

    /**
     * Hands a pending refund to a person: flagged once, alerted once, and
     * skipped by the sweeper after (like a charge, S6).
     */
    private function attention(string $id, string $why): void
    {
        $flagged = $this->table('merchant_refunds')->where('id', $id)->whereNull('needs_attention_at')
            ->update(['needs_attention_at' => Carbon::now(), 'updated_at' => Carbon::now()]) === 1;

        if (! $flagged) {
            return;
        }

        $this->audit->record(
            action: 'merchant_refund.needs_attention',
            resourceType: 'merchant_refund',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: ['by' => 'sweeper'],
        );
        Log::critical("{$why}; left pending, a person decides.", ['merchant_refund_id' => $id]);
    }

    /**
     * The refund a request with the same key already opened — for this
     * payment, amount and reason — or key reuse.
     */
    private function already(MerchantRefundView $existing, string $paymentId, ?Money $amount, ?MerchantRefundReason $reason): MerchantRefundView
    {
        if ($existing->paymentId !== $paymentId || ($amount !== null && ! $existing->amount->equals($amount)) || $existing->reason !== $reason) {
            throw RequestKeyReused::make();
        }

        return $existing;
    }

    /**
     * The provider call with the row's own key, and what follows from it.
     */
    private function call(string $id, MerchantPaymentView $payment, string $provider, string $account, string $intent, ?MerchantRefundReason $reason, bool $replay = false): void
    {
        $refund = $this->payments->findRefund($id) ?? throw MerchantPaymentNotFound::for('refund');

        // From here a provider refund of this amount may be this one (N1).
        $this->payments->markRefundSent($id);

        try {
            $answer = $this->gatewayFor($provider)->refundMerchantPayment(new MerchantRefundRequest(
                accountReference: $account,
                intentReference: $intent,
                refundId: $id,
                amount: $refund->amount,
                refundPlatformFee: ! $payment->platformFee->isZero(),
                reason: $reason,
                // From the row, never from the caller (ADR 0012 12.).
                idempotencyKey: "merchant-refund:{$id}",
            ));
        } catch (GatewayCallFailed $failed) {
            if (in_array($failed->failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)) {
                Log::warning('A merchant refund got no answer; left pending for the sweeper.', ['merchant_refund_id' => $id]);

                return;
            }

            if ($replay) {
                // A replay refused: the provider may be refusing the replay,
                // not the refund. Pending, and a person's (S1).
                $this->attention($id, 'A replay of an unanswered merchant refund was refused');

                return;
            }

            $this->payments->moveRefundTo($id, MerchantRefundStatus::Canceled);

            throw MerchantRefundRefused::make();
        } catch (GatewayRequestNotSent $notSent) {
            if ($replay) {
                // The replay did not leave; the first call may have.
                $this->attention($id, 'A replay of an unanswered merchant refund could not be sent');

                return;
            }

            // Ours, before the request could leave: nothing moved, and the
            // caller's key may make a new attempt.
            $this->payments->moveRefundTo($id, MerchantRefundStatus::Canceled);
            $this->table('merchant_refunds')->where('id', $id)->update(['request_key' => null, 'updated_at' => Carbon::now()]);

            throw $notSent;
        } catch (Throwable $failed) {
            // After the request left (an answer we could not read): the money
            // may have moved. Pending, for the sweeper (S2).
            Log::critical('A merchant refund failed after the request left; left pending for the sweeper.', [
                'merchant_refund_id' => $id,
                'exception' => $failed::class,
            ]);

            return;
        }

        if ($answer->accountReference !== $account || $answer->livemode !== $this->tenants->mode()->isLive() || ! $answer->amount->equals($refund->amount)) {
            Log::critical('A merchant refund was answered for another account, world or amount; left pending.', ['merchant_refund_id' => $id]);

            return;
        }

        try {
            $this->payments->attachRefundReference($id, $answer->reference);
            $this->payments->moveRefundTo($id, $answer->status);
        } catch (Throwable $failed) {
            // The money may have moved: the refund stays pending, and the
            // sweeper's replay (same key) or the provider's next event brings
            // it to the provider's word.
            Log::critical('A merchant refund could not be recorded after the provider answered; left pending.', [
                'merchant_refund_id' => $id,
                'exception' => $failed::class,
            ]);
        }
    }

    /**
     * Read-back refunds into the mirror — each only if it gives back a charge
     * of OURS on this account, in this world (ADR 0012 11., B1).
     *
     * @param  list<MerchantRefundReadback>  $reads
     */
    private function mirror(string $provider, string $account, array $reads, bool $livemode, ?MerchantPaymentView $payment): CheckoutSettlement
    {
        $outcome = $payment === null ? CheckoutSettlement::Unknown : CheckoutSettlement::Settled;

        // The provider lists newest first; the mirror computes each fee share
        // from the totals before it, oldest first.
        foreach (array_reverse($reads) as $read) {
            if ($read->livemode !== $livemode || $read->accountReference !== $account) {
                Log::critical('A merchant refund read back in another world or account; ignored.', ['provider' => $provider]);

                return CheckoutSettlement::Mismatch;
            }

            $owner = $read->chargeReference === null ? null : $this->payments->findByCharge($provider, $account, $read->chargeReference);

            if ($owner === null) {
                continue;
            }

            try {
                $this->payments->recordRefund($owner->id, new MerchantRefundDraft(
                    amount: $read->amount,
                    // Ours is found by its reference or adopted; any other on
                    // our charge is the merchant's own, from the dashboard.
                    origin: RefundOrigin::Provider,
                    status: $read->status,
                    providerReference: $read->reference,
                ));
            } catch (MerchantRefundExceedsPayment) {
                // The provider gave it; only a pending row of ours keeps it
                // out of the mirror. The fact is recorded, a person looks,
                // and the next read mirrors it once that row settles.
                $this->audit->record(
                    action: 'merchant_refund.provider_refund_unrecorded',
                    resourceType: 'merchant_payment',
                    resourceId: $owner->id,
                    actor: $this->actors->actor(),
                    changes: ['amount_minor' => $read->amount->amountMinor, 'currency' => $read->amount->currency->code],
                );
                Log::critical('A provider refund on a merchant charge would take the mirror over the payment with our pending refunds; recorded for a person.', [
                    'merchant_payment_id' => $owner->id,
                ]);

                continue;
            }

            $outcome = CheckoutSettlement::Settled;
        }

        return $outcome;
    }

    private function gatewayFor(string $provider): ConnectGateway
    {
        $gateway = $this->gateways->make($provider);
        $gateway->capabilities()->require('connect');

        if (! $gateway instanceof ConnectGateway) {
            throw UnsupportedCapability::of('connect');
        }

        return $gateway;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
