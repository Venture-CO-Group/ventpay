<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantOffPlatformCharges;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\MerchantPayment\CardBrand;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\OffPlatformChargeView;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Off-platform charges on cards ventPay cloned onto merchants (Connect V6b,
 * HUMAN-QUEUE #169 (b), the owner's mitigation): see the contract.
 *
 * Cheap where it can be: a merchant with no cloned card is never asked about —
 * its own traffic (every charge its own checkout makes) costs the provider's
 * rate limit nothing. Where a clone exists, the charge is read back from the
 * merchant's account and recognised by the card it used, held against the world
 * and account asked on; the event's own payload is not looked at at all.
 * Nothing here moves or mirrors money: an observation row, an audit line, an
 * outbox event — never a merchant payment, never a ledger entry.
 */
final readonly class GatewayMerchantOffPlatformCharges implements MerchantOffPlatformCharges
{
    /** The provider remembers an idempotency key this long (less an hour): past it nothing of ours is in flight. */
    private const REPLAY_WINDOW_HOURS = 23;

    public function __construct(
        private DatabaseManager $database,
        private GatewayFactory $gateways,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Outbox $outbox,
        private Customers $customers,
        private Currencies $currencies,
    ) {}

    public function observe(string $provider, string $accountReference, string $intentReference, bool $livemode): CheckoutSettlement
    {
        $merchantId = $this->table('merchant_gateway_accounts')
            ->where('provider', $provider)
            ->where('account_reference', $accountReference)
            ->value('merchant_id');

        if (! is_string($merchantId)) {
            return CheckoutSettlement::Unknown;
        }

        /** @var list<object> $clones */
        $clones = $this->table('merchant_payment_methods')
            ->where('merchant_id', $merchantId)
            ->where('scope', 'platform')
            ->get(['id', 'customer_id', 'provider_reference'])
            ->all();

        if ($clones === []) {
            // Nothing of ours on this account can be charged from outside.
            return CheckoutSettlement::Unknown;
        }

        $read = $this->gatewayFor($provider)->retrieveMerchantIntent($accountReference, $intentReference);

        if ($read->reference !== $intentReference || $read->accountReference !== $accountReference || $read->livemode !== $livemode) {
            Log::critical('A Connect charge read back with another account or world than the event named; ignored.', ['provider' => $provider]);

            return CheckoutSettlement::Mismatch;
        }

        // A charge of ours whose answer was not recorded (the process died between
        // the call and its record): the label ventPay put on it names a payment it
        // holds as in flight on one of these cards, no older than the provider remembers
        // its key. That is ours — retried until the sweeper has recorded it — never the
        // merchant's. A label that names anything else decides nothing.
        if ($read->paymentLabel !== null && Str::isUuid($read->paymentLabel) && $this->table('merchant_payments')
            ->where('id', $read->paymentLabel)
            ->whereIn('payment_method_id', array_map(fn (object $c): string => (string) $c->id, $clones))
            ->where('off_session', true)
            ->where('status', MerchantPaymentStatus::Processing->value)
            ->whereNull('intent_reference')
            ->where('created_at', '>', Carbon::now()->subHours(self::REPLAY_WINDOW_HOURS))
            ->exists()) {
            return CheckoutSettlement::NotYet;
        }

        $clone = null;

        foreach ($clones as $candidate) {
            if ($read->paymentMethodReference !== null && hash_equals((string) $candidate->provider_reference, $read->paymentMethodReference)) {
                $clone = $candidate;

                break;
            }
        }

        if ($clone === null) {
            // The merchant's own business.
            return CheckoutSettlement::Unknown;
        }

        try {
            $this->record($provider, $accountReference, $merchantId, $clone, $read, $livemode);
        } catch (UniqueConstraintViolationException) {
            // The same charge named by two events at once: the first one wrote it.
            $this->record($provider, $accountReference, $merchantId, $clone, $read, $livemode);
        }

        return CheckoutSettlement::Settled;
    }

    public function forMerchant(string $merchantId, int $limit = 50): array
    {
        if (! Str::isUuid($merchantId)) {
            return [];
        }

        // One query: the observation and its card together (no N+1).
        return array_values(array_map(fn (object $row): OffPlatformChargeView => new OffPlatformChargeView(
            id: (string) $row->id,
            merchantId: (string) $row->merchant_id,
            merchantPaymentMethodId: (string) $row->merchant_payment_method_id,
            amount: Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
            state: MerchantIntentState::from((string) $row->state),
            cardBrand: CardBrand::tryFrom((string) $row->brand) ?? CardBrand::Other,
            cardLast4: (string) $row->last4,
            detectedAt: new DateTimeImmutable((string) $row->detected_at),
        ), $this->table('merchant_off_platform_charges as o')
            ->join('merchant_payment_methods as m', 'm.id', '=', 'o.merchant_payment_method_id')
            ->where('o.merchant_id', $merchantId)
            ->orderByDesc('o.detected_at')
            ->orderByDesc('o.id')
            ->limit(max(1, $limit))
            ->get(['o.id', 'o.merchant_id', 'o.merchant_payment_method_id', 'o.amount_minor', 'o.currency', 'o.state', 'o.detected_at', 'm.brand', 'm.last4'])
            ->all()));
    }

    public function countFor(string $merchantId): int
    {
        return Str::isUuid($merchantId) ? $this->table('merchant_off_platform_charges')->where('merchant_id', $merchantId)->count() : 0;
    }

    /**
     * @param  MerchantIntentReadback  $read
     */
    private function record(string $provider, string $account, string $merchantId, object $clone, $read, bool $livemode): void
    {
        $this->database->connection()->transaction(function () use ($provider, $account, $merchantId, $clone, $read, $livemode): void {
            $now = Carbon::now();
            $state = $read->state->value;

            $existing = $this->table('merchant_off_platform_charges')
                ->where('provider', $provider)->where('livemode', $livemode)->where('intent_reference', $read->reference)
                ->lockForUpdate()->first();

            if ($existing !== null) {
                $changed = (string) $existing->state !== $state;

                $this->table('merchant_off_platform_charges')->where('id', $existing->id)->update([
                    'state' => $state,
                    'charge_reference' => $read->chargeReference ?? $existing->charge_reference,
                    'last_seen_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($changed) {
                    $this->audit->record(
                        action: 'merchant_off_platform_charge.updated',
                        resourceType: 'merchant_off_platform_charge',
                        resourceId: (string) $existing->id,
                        actor: $this->actors->actor(),
                        changes: ['from' => (string) $existing->state, 'to' => $state],
                    );
                }

                return;
            }

            $id = (string) Str::uuid();

            $this->table('merchant_off_platform_charges')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'livemode' => $livemode,
                'merchant_id' => $merchantId,
                'customer_id' => (string) $clone->customer_id,
                'merchant_payment_method_id' => (string) $clone->id,
                'provider' => $provider,
                'account_reference' => $account,
                'intent_reference' => $read->reference,
                'charge_reference' => $read->chargeReference,
                'amount_minor' => $read->amount->amountMinor,
                'currency' => $read->amount->currency->code,
                'state' => $state,
                'detected_at' => $now,
                'last_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // ventPay ids and amounts: no provider reference, no card detail.
            $this->audit->record(
                action: 'merchant_off_platform_charge.observed',
                resourceType: 'merchant_off_platform_charge',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'merchant_id' => $merchantId,
                    'merchant_payment_method_id' => (string) $clone->id,
                    'amount_minor' => $read->amount->amountMinor,
                    'currency' => $read->amount->currency->code,
                    'state' => $state,
                ],
            );

            $customerRef = $this->customers->externalRefOf((string) $clone->customer_id);
            $merchantRef = $this->table('merchants')->where('id', $merchantId)->value('external_ref');

            // Once per charge, in the same transaction as the observation. Scalars
            // and ventPay ids only; the prefix filter reads both references.
            $this->outbox->recordOnce(new OutboxEvent('merchant.off_platform_charge_detected', [
                'merchant_off_platform_charge_id' => $id,
                'merchant_id' => $merchantId,
                'merchant_payment_method_id' => (string) $clone->id,
                'amount_minor' => $read->amount->amountMinor,
                'currency' => $read->amount->currency->code,
                'state' => $state,
                'customer_ref' => is_string($customerRef) ? $customerRef : null,
                'merchant_ref' => is_string($merchantRef) ? $merchantRef : null,
            ]), 'merchant.off_platform_charge_detected:'.$id);
        });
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
