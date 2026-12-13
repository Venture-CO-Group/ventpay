<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantPlatformCards;
use App\Modules\Payments\Domain\Gateway\ClonePaymentMethodRequest;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\MerchantPayment\CardBrand;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardChoice;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardClone;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardNotOffered;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardPending;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardRequest;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A guest's platform saved card at a merchant (Connect V6b, ADR 0012 14. (a),
 * HUMAN-QUEUE #169 — owner decision (b)). See the contract for the three steps.
 *
 * Only the guest's OWN card is ever cloned: it is found through the guest the
 * payment link names, never through an id alone. Another guest's card, a
 * detached one, one saved without a mandate or at another provider, and one
 * that does not exist are one answer (`PlatformCardNotOffered`).
 *
 * The clone's idempotency key is derived from the guest's acceptance on the
 * page, so a lost answer and a retry clone the SAME card; the card's own keys
 * (`merchant-payment-method:<id>:attach` / `:detach`) come from the record.
 * Nothing here is written to a log or the audit trail that identifies a card:
 * ventPay ids only.
 */
final readonly class GatewayMerchantPlatformCards implements MerchantPlatformCards
{
    public function __construct(
        private DatabaseManager $database,
        private GatewayFactory $gateways,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function choicesFor(string $merchantId, string $customerId): array
    {
        $provider = $this->providerOf($merchantId);

        if ($provider === null || ! Str::isUuid($customerId)) {
            return [];
        }

        return array_values(array_map(fn (object $row): PlatformCardChoice => new PlatformCardChoice(
            id: (string) $row->id,
            brand: CardBrand::tryFrom((string) $row->brand) ?? CardBrand::Other,
            lastFour: (string) $row->last_four,
            expMonth: $row->exp_month === null ? null : (int) $row->exp_month,
            expYear: $row->exp_year === null ? null : (int) $row->exp_year,
        ), $this->offerable($provider, $customerId)
            ->get(['id', 'brand', 'last_four', 'exp_month', 'exp_year'])->all()));
    }

    public function clone(PlatformCardRequest $request): PlatformCardClone
    {
        $link = $this->table('merchant_gateway_accounts')->where('merchant_id', $request->merchantId)->first(['provider', 'account_reference']);

        if ($link === null || ! Str::isUuid($request->customerId) || ! Str::isUuid($request->platformPaymentMethodId)) {
            throw PlatformCardNotOffered::make();
        }

        $provider = (string) $link->provider;
        $account = (string) $link->account_reference;
        $card = $this->offerable($provider, $request->customerId)->where('id', $request->platformPaymentMethodId)->first();

        if ($card === null) {
            throw PlatformCardNotOffered::make();
        }

        $live = $this->table('merchant_payment_methods as m')
            ->join('merchant_mandates as d', 'd.id', '=', 'm.mandate_id')
            ->where('m.merchant_id', $request->merchantId)
            ->where('m.customer_id', $request->customerId)
            ->where('m.cloned_from_payment_method_id', $request->platformPaymentMethodId)
            ->whereNull('m.detached_at')
            ->first(['m.id', 'm.provider_reference', 'm.brand', 'm.last4', 'm.exp_month', 'm.exp_year', 'm.provider_attached_at', 'm.pending_mandate_id', 'd.pending_since']);

        if ($live !== null && ($live->provider_attached_at === null || $live->pending_since !== null || $live->pending_mandate_id !== null)) {
            // An earlier attempt with this card is still waiting for its first
            // charge: not ours to race, and not to cut off from under it.
            throw PlatformCardPending::make();
        }

        if ($live !== null) {
            // The same card already attached, its mandate in force: nothing to clone.
            return new PlatformCardClone(
                merchantId: $request->merchantId,
                customerId: $request->customerId,
                platformPaymentMethodId: $request->platformPaymentMethodId,
                providerReference: (string) $live->provider_reference,
                merchantCustomerReference: (string) $this->table('merchant_customers')
                    ->where('merchant_id', $request->merchantId)->where('customer_id', $request->customerId)->value('provider_reference'),
                brand: (string) $live->brand,
                lastFour: (string) $live->last4,
                expMonth: (int) $live->exp_month,
                expYear: (int) $live->exp_year,
                existingMethodId: (string) $live->id,
            );
        }

        $gateway = $this->gatewayFor($provider);

        $platformCustomer = $this->table('gateway_customers')
            ->where('customer_id', $request->customerId)
            ->where('provider', $provider)
            ->where('livemode', $this->tenants->mode()->isLive())
            ->value('gateway_reference');

        if (! is_string($platformCustomer)) {
            throw PlatformCardNotOffered::make();
        }

        $known = $this->table('merchant_customers')
            ->where('merchant_id', $request->merchantId)->where('customer_id', $request->customerId)->value('provider_reference');

        // The guest at the merchant: derived from the pair, never random, so a
        // retry reaches the customer the first call made. Recorded only when
        // the mandate is (`keep()`): a refused clone leaves nothing of ours.
        $merchantCustomer = is_string($known) ? $known : $gateway->createMerchantCustomer(
            $account,
            $request->customerId,
            "merchant-customer:{$request->merchantId}:{$request->customerId}",
        );

        $cloned = $gateway->cloneMerchantPaymentMethod(new ClonePaymentMethodRequest(
            accountReference: $account,
            platformCustomerReference: $platformCustomer,
            platformPaymentMethodReference: (string) $card->gateway_token,
            idempotencyKey: 'merchant-pm-clone:'.$request->requestKey,
        ));

        if ($cloned->livemode !== $this->tenants->mode()->isLive()) {
            // The provider's own world is not the one asked in: not a card to keep.
            throw GatewayCallFailed::because('clone a saved card', GatewayFailure::RequestRejected);
        }

        return new PlatformCardClone(
            merchantId: $request->merchantId,
            customerId: $request->customerId,
            platformPaymentMethodId: $request->platformPaymentMethodId,
            providerReference: $cloned->reference,
            merchantCustomerReference: $merchantCustomer,
            brand: $cloned->brand,
            lastFour: $cloned->lastFour,
            expMonth: $cloned->expMonth,
            expYear: $cloned->expYear,
            existingMethodId: null,
        );
    }

    public function keep(PlatformCardClone $clone, MandateOffer $offer, DateTimeImmutable $acceptedAt): string
    {
        return $this->database->connection()->transaction(function () use ($clone, $offer, $acceptedAt): string {
            $now = Carbon::now();
            $tenant = $this->tenants->id();
            $live = $this->tenants->mode()->isLive();

            $recorded = $this->table('merchant_customers')->insertOrIgnore([
                'id' => $customerRecord = (string) Str::uuid(),
                'tenant_id' => $tenant,
                'livemode' => $live,
                'merchant_id' => $clone->merchantId,
                'customer_id' => $clone->customerId,
                'provider_reference' => $clone->merchantCustomerReference,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($recorded === 1) {
                // Who is now known at which merchant — not the provider's id.
                $this->audit->record(
                    action: 'merchant_customer.recorded',
                    resourceType: 'merchant_customer',
                    resourceId: $customerRecord,
                    actor: $this->actors->actor(),
                    changes: ['merchant_id' => $clone->merchantId, 'customer_id' => $clone->customerId],
                );
            }

            // The card's row, under the caller's lock on the link: a second attempt
            // that got here by another path finds the first one's and stops.
            $current = $this->table('merchant_payment_methods')
                ->where('merchant_id', $clone->merchantId)
                ->where('customer_id', $clone->customerId)
                ->where('cloned_from_payment_method_id', $clone->platformPaymentMethodId)
                ->whereNull('detached_at')
                ->lockForUpdate()
                ->first(['id', 'mandate_id']);

            if (($current === null) !== ($clone->existingMethodId === null) || ($current !== null && (string) $current->id !== $clone->existingMethodId)) {
                throw PlatformCardPending::make();
            }

            $mandateId = (string) Str::uuid();

            $this->table('merchant_mandates')->insert([
                'id' => $mandateId,
                'tenant_id' => $tenant,
                'livemode' => $live,
                'merchant_id' => $clone->merchantId,
                'customer_id' => $clone->customerId,
                'text_version' => $offer->textVersion,
                'text' => $offer->text,
                'purposes' => json_encode($offer->purposeValues(), JSON_THROW_ON_ERROR),
                'max_amount_minor' => $offer->maxAmount->amountMinor,
                'max_charges_per_day' => $offer->maxChargesPerDay,
                'currency' => $offer->maxAmount->currency->code,
                'accepted_at' => $acceptedAt,
                // No geo source, and never from the IP (12th prohibition).
                'accepted_country' => null,
                // In force only after the first guest-present charge succeeded.
                'pending_since' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($clone->existingMethodId !== null) {
                // The same clone again: the older consent STAYS in force — the card is
                // the guest's, and whoever holds a forwarded link must not be able to
                // end it by failing a challenge. The newer one waits, pending, and
                // `activate()` swaps them when the new first charge succeeds.
                $this->table('merchant_payment_methods')->where('id', $clone->existingMethodId)->update([
                    'pending_mandate_id' => $mandateId,
                    'updated_at' => $now,
                ]);
                $methodId = $clone->existingMethodId;
            } else {
                $methodId = (string) Str::uuid();

                $this->table('merchant_payment_methods')->insert([
                    'id' => $methodId,
                    'tenant_id' => $tenant,
                    'livemode' => $live,
                    'merchant_id' => $clone->merchantId,
                    'customer_id' => $clone->customerId,
                    'mandate_id' => $mandateId,
                    'scope' => 'platform',
                    'type' => 'card',
                    'brand' => (CardBrand::tryFrom($clone->brand) ?? CardBrand::Other)->value,
                    'last4' => $clone->lastFour,
                    'exp_month' => $clone->expMonth,
                    'exp_year' => $clone->expYear,
                    'provider_reference' => $clone->providerReference,
                    'cloned_from_payment_method_id' => $clone->platformPaymentMethodId,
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
                    'merchant_id' => $clone->merchantId,
                    'text_version' => $offer->textVersion,
                    'max_amount_minor' => $offer->maxAmount->amountMinor,
                    'max_charges_per_day' => $offer->maxChargesPerDay,
                    'currency' => $offer->maxAmount->currency->code,
                ],
            );

            // The platform card it came from, by ventPay's id; never a reference.
            $this->audit->record(
                action: 'merchant_payment_method.cloned',
                resourceType: 'merchant_payment_method',
                resourceId: $methodId,
                actor: $this->actors->actor(),
                changes: [
                    'merchant_id' => $clone->merchantId,
                    'cloned_from_payment_method_id' => $clone->platformPaymentMethodId,
                    'mandate_id' => $mandateId,
                    'reused' => $clone->existingMethodId !== null,
                ],
            );

            return $methodId;
        });
    }

    public function activate(string $methodId): void
    {
        if (! Str::isUuid($methodId)) {
            return;
        }

        $this->database->connection()->transaction(function () use ($methodId): void {
            $card = $this->table('merchant_payment_methods')->where('id', $methodId)->whereNull('detached_at')->lockForUpdate()->first();

            if ($card === null) {
                return;
            }

            $now = Carbon::now();
            $becoming = $card->pending_mandate_id !== null ? (string) $card->pending_mandate_id : (string) $card->mandate_id;

            $in = $this->table('merchant_mandates')->where('id', $becoming)->whereNull('revoked_at')->whereNotNull('pending_since')
                ->update(['pending_since' => null, 'updated_at' => $now]);

            if ($in === 0) {
                return;
            }

            if ($card->pending_mandate_id !== null) {
                // The reused card: the older consent ends as the newer begins, in this
                // transaction — never two in force on a card, never a gap.
                $this->table('merchant_mandates')->where('id', $card->mandate_id)->whereNull('revoked_at')
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);
                $this->audit->record(
                    action: 'merchant_mandate.revoked',
                    resourceType: 'merchant_mandate',
                    resourceId: (string) $card->mandate_id,
                    actor: $this->actors->actor(),
                    changes: ['merchant_id' => (string) $card->merchant_id, 'by' => 'replaced_by_newer_consent'],
                );
            }

            $this->table('merchant_payment_methods')->where('id', $methodId)->update([
                'mandate_id' => $becoming,
                'pending_mandate_id' => null,
                'provider_attached_at' => $card->provider_attached_at ?? $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'merchant_mandate.activated',
                resourceType: 'merchant_mandate',
                resourceId: $becoming,
                actor: $this->actors->actor(),
                changes: ['merchant_id' => (string) $card->merchant_id, 'merchant_payment_method_id' => $methodId],
            );
        });
    }

    /**
     * The guest's own platform cards that can be offered at a provider: not
     * detached, with a platform mandate in force, and with what a person
     * recognises them by.
     */
    private function offerable(string $provider, string $customerId): Builder
    {
        return $this->table('payment_methods')
            ->where('customer_id', $customerId)
            ->where('provider', $provider)
            ->whereNull('detached_at')
            ->whereNotNull('brand')
            ->whereNotNull('last_four')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('mandates')
                ->whereColumn('mandates.payment_method_id', 'payment_methods.id')
                ->whereNull('mandates.revoked_at'))
            ->orderBy('created_at')
            ->orderBy('id');
    }

    private function providerOf(string $merchantId): ?string
    {
        $provider = Str::isUuid($merchantId)
            ? $this->table('merchant_gateway_accounts')->where('merchant_id', $merchantId)->value('provider')
            : null;

        return is_string($provider) ? $provider : null;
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
